#!/bin/bash
# Horde CI - Privileged Operations Script
#
# This script performs all operations that require root privileges:
# - Adding the packages.sury.org PHP repository
# - Running apt-get update
# - Installing PHP versions (whichever versions Ondrej Sury packages.sury.org currently ships)
# - Installing PHP extensions
# - Installing 389-ds-base for live LDAP integration tests
# - Installing and preparing MySQL / PostgreSQL for integration tests
#
# This script is designed to be called by horde-components CI setup
# and should be allowed via sudoers for passwordless execution.
#
# Location: /usr/local/bin/horde-ci-sudo-helper
# Sudoers: <user> ALL=(ALL) NOPASSWD: /usr/local/bin/horde-ci-sudo-helper

set -e

# Only accept specific operations
OPERATION="$1"
shift

case "$OPERATION" in
    add-ppa)
        # Add the Ondrej Sury packages.sury.org repository. It serves the
        # same packages as the ondrej/php PPA without depending on
        # Launchpad, which is frequently unavailable.
        export DEBIAN_FRONTEND=noninteractive
        apt-get update -qq
        apt-get install -y ca-certificates curl >/dev/null
        curl -sSLo /tmp/debsuryorg-archive-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb
        dpkg -i /tmp/debsuryorg-archive-keyring.deb
        rm -f /tmp/debsuryorg-archive-keyring.deb /etc/apt/sources.list.d/php.list
        . /etc/os-release
        cat > /etc/apt/sources.list.d/php.sources <<EOF
Types: deb
URIs: https://packages.sury.org/php/
Suites: ${VERSION_CODENAME}
Components: main
Signed-By: /usr/share/keyrings/debsuryorg-archive-keyring.gpg
EOF
        apt-get update -qq
        ;;

    install-php)
        # Install PHP version
        # Usage: install-php 8.4
        #
        # The regex only enforces the shape MAJOR.MINOR so command
        # injection via shell metacharacters is impossible. Deciding
        # which versions are actually installable is not this script's
        # job: PhpInstaller picks the matrix, Ondrej Sury packages.sury.org decides what
        # apt can resolve, and apt's own "Unable to locate package ..."
        # is the authoritative signal. Hard-coding a version range here
        # (previously ^8\.[2-5]$) silently breaks the day PHP 8.6 or 9.0
        # ships.
        PHP_VERSION="$1"
        if [[ ! "$PHP_VERSION" =~ ^[0-9]+\.[0-9]+$ ]]; then
            echo "ERROR: Invalid PHP version: $PHP_VERSION" >&2
            exit 1
        fi
        DEBIAN_FRONTEND=noninteractive apt-get install -y "php${PHP_VERSION}-cli"
        ;;

    install-extension)
        # Install PHP extension
        # Usage: install-extension 8.4 curl
        PHP_VERSION="$1"
        EXTENSION="$2"
        if [[ ! "$PHP_VERSION" =~ ^[0-9]+\.[0-9]+$ ]]; then
            echo "ERROR: Invalid PHP version: $PHP_VERSION" >&2
            exit 1
        fi
        if [[ ! "$EXTENSION" =~ ^[a-z0-9_-]+$ ]]; then
            echo "ERROR: Invalid extension name: $EXTENSION" >&2
            exit 1
        fi
        # The helper's exit code is the apt-get exit code.
        # Previously this line had `2>&1 | grep -v "Unable to locate
        # package" || true` which swallowed both the error AND the exit
        # code: When apt couldn't find php${PHP_VERSION}-${EXTENSION},
        # the helper still exited 0 and ExtensionInstaller thought the
        # install had succeeded. The downstream composer install then
        # failed cryptically.
        DEBIAN_FRONTEND=noninteractive apt-get install -y "php${PHP_VERSION}-${EXTENSION}"
        ;;

    install-389ds)
        # Install 389-ds-base and the LDAP client tools without creating
        # an instance.
        export DEBIAN_FRONTEND=noninteractive
        apt-get install -y 389-ds-base ldap-utils
        SKELETON=/var/lib/horde-ci/389ds-skeleton
        rm -rf "$SKELETON"
        mkdir -p "$SKELETON"
        cp -a /etc/dirsrv/config /etc/dirsrv/schema "$SKELETON/"
        chmod -R a+rX "$SKELETON"
        # Some versions of the package may start a default service. The tests use their own.
        systemctl disable --now dirsrv@localhost >/dev/null 2>&1 || true
        echo "skeleton: $SKELETON"
        ;;

    setup-mysql)
        # Distro MySQL server with a CI user who may create the
        # per-lane horde_ci_* databases. Root keeps socket authentication.
        # Usage: setup-mysql <file holding the CI user's password>
        CI_PW="$(cat "$1")"
        [[ "$CI_PW" =~ ^[A-Za-z0-9]{16,}$ ]] || { echo "Invalid password file" >&2; exit 1; }
        export DEBIAN_FRONTEND=noninteractive
        apt-get install -y mysql-server
        systemctl start mysql 2>/dev/null || service mysql start
        for _ in $(seq 1 30); do
            mysqladmin ping --silent && break
            sleep 1
        done
        mysql -u root <<SQL
CREATE USER IF NOT EXISTS 'horde-ci-user'@'localhost' IDENTIFIED BY '$CI_PW';
CREATE USER IF NOT EXISTS 'horde-ci-user'@'%' IDENTIFIED BY '$CI_PW';
ALTER USER 'horde-ci-user'@'localhost' IDENTIFIED BY '$CI_PW';
ALTER USER 'horde-ci-user'@'%' IDENTIFIED BY '$CI_PW';
GRANT ALL PRIVILEGES ON \`horde\\_ci\\_%\`.* TO 'horde-ci-user'@'localhost';
GRANT ALL PRIVILEGES ON \`horde\\_ci\\_%\`.* TO 'horde-ci-user'@'%';
FLUSH PRIVILEGES;
SQL
        ;;

    setup-postgresql)
        # Distro PostgreSQL server with a CI role that may create the
        # per-lane horde_ci_* databases.
        # Usage: setup-postgresql <file holding the CI user's password>
        CI_PW="$(cat "$1")"
        [[ "$CI_PW" =~ ^[A-Za-z0-9]{16,}$ ]] || { echo "Invalid password file" >&2; exit 1; }
        export DEBIAN_FRONTEND=noninteractive
        apt-get install -y postgresql
        systemctl start postgresql 2>/dev/null || service postgresql start
        for _ in $(seq 1 30); do
            pg_isready -q && break
            sleep 1
        done
        runuser -u postgres -- psql -X -v ON_ERROR_STOP=1 <<SQL
SELECT 'CREATE ROLE "horde-ci-user" LOGIN CREATEDB PASSWORD ''$CI_PW'''
WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'horde-ci-user') \gexec
ALTER ROLE "horde-ci-user" PASSWORD '$CI_PW';
SQL
        ;;

    check-php)
        # Check if PHP version is installed
        # Usage: check-php 8.4
        PHP_VERSION="$1"
        if [ -x "/usr/bin/php${PHP_VERSION}" ]; then
            echo "installed"
        else
            echo "not-installed"
        fi
        ;;

    *)
        echo "ERROR: Unknown operation: $OPERATION" >&2
        echo "Valid operations: add-ppa, install-php, install-extension, install-389ds, setup-mysql, setup-postgresql, check-php" >&2
        exit 1
        ;;
esac
