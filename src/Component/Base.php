<?php

/**
 * Represents base functionality for a component.
 *
 * @category Horde
 * @package  Components
 * @author   Gunnar Wrobel <wrobel@pardus.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

namespace Horde\Components\Component;

use Horde\Components\Component;
use Horde\Components\Exception;
use Horde\Components\Exception\Pear as PearException;
use Horde\Components\Helper\Commit as HelperCommit;
use Horde\Components\Helper\Root as HelperRoot;
use Horde\Components\Pear\Environment as PearEnvironment;
use Horde\Components\Wrapper\HordeYml as WrapperHordeYml;
use Horde\Components\Wrapper\PackageXml as WrapperPackageXml;
use Horde\Http\HordeClientWrapper;
use Horde\Http\Client\Curl;
use Horde\Http\Client\Options;
use Horde\Http\RequestFactory;
use Horde\Http\StreamFactory;
use Horde\Http\ResponseFactory;
use Horde\Http\ClientException;
use stdClass;
use Horde_Pear_Package_Xml;

/**
 * Represents base functionality for a component.
 *
 * Copyright 2011-2026 Horde LLC (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @category Horde
 * @package  Components
 * @author   Gunnar Wrobel <wrobel@pardus.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
abstract class Base implements Component
{
    /**
    * Constructor.
    *
     * @param Factory $_factory Generator for additional helpers.
    */
    public function __construct(private readonly Factory $_factory) {}

    /**
     * Return the name of the component.
     *
     * @return string The component name.
     * @throws Exception
     */
    public function getName(): string
    {
        return $this->getPackageXml()->getName();
    }

    /**
     * Return the component summary.
     *
     * @return string The summary of the component.
     * @throws Exception
     */
    public function getSummary(): string
    {
        return $this->getPackageXml()->getSummary();
    }

    /**
     * Return the component description.
     *
     * @return string The description of the component.
     * @throws Exception
     */
    public function getDescription(): string
    {
        return $this->getPackageXml()->getDescription();
    }

    /**
     * Return the version of the component.
     *
     * @return string The component version.
     * @throws Exception
     */
    public function getVersion(): string
    {
        return $this->getPackageXml()->getVersion();
    }

    /**
     * Returns the previous version of the component.
     *
     * @return string The previous component version.
     * @throws Exception
     */
    public function getPreviousVersion(): string
    {
        $previousVersion = null;
        $currentVersion = $this->getVersion();
        $currentState = $this->getState();
        $versions = $this->getPackageXml()->getVersions();
        usort(
            $versions,
            fn($a, $b) => version_compare($a['version'], $b['version'])
        );
        foreach ($versions as $version) {
            // If this is a stable version we want the previous stable version,
            // otherwise use any previous version.
            if ($currentState == 'stable'
                && $version['stability'] != 'stable') {
                continue;
            }
            if (version_compare($version['version'], $currentVersion, '>=')) {
                return $previousVersion;
            }
            $previousVersion = $version['version'];
        }
        return $previousVersion;
    }

    /**
     * Return the last release date of the component.
     *
     * @return string The date.
     * @throws Exception
     */
    public function getDate(): string
    {
        return $this->getPackageXml()->getDate();
    }

    /**
     * Return the channel of the component.
     *
     * @return string The component channel.
     * @throws Exception
     */
    public function getChannel(): string
    {
        return $this->getPackageXml()->getChannel();
    }

    /**
     * Return the dependencies for the component.
     *
     * @return array The component dependencies.
     * @throws Exception
     */
    public function getDependencies(): array
    {
        return $this->getPackageXml()->getDependencies();
    }

    /**
     * Return the stability of the release or api.
     *
     * @param string $key "release" or "api"
     *
     * @return string The stability.
     * @throws Exception
     */
    public function getState($key = 'release'): string
    {
        return $this->getPackageXml()->getState($key);
    }

    /**
     * Return the package lead developers.
     *
     * @return string The package lead developers.
     * @throws Exception
     */
    public function getLeads()
    {
        return $this->getPackageXml()->getLeads();
    }

    /**
     * Return the component license.
     *
     * @return string The component license.
     * @throws Exception
     */
    public function getLicense()
    {
        return $this->getPackageXml()->getLicense();
    }

    /**
     * Return the component license URI.
     *
     * @return string The component license URI.
     * @throws Exception
     */
    public function getLicenseLocation(): string
    {
        return $this->getPackageXml()->getLicenseLocation();
    }

    /**
     * Return the package notes.
     *
     * @return string The notes for the current release.
     * @throws Exception
     */
    public function getNotes()
    {
        return $this->getPackageXml()->getNotes();
    }

    /**
     * Indicate if the component has a local package.xml.
     *
     * @return bool True if a package.xml exists.
     */
    public function hasLocalPackageXml(): bool
    {
        return false;
    }

    /**
     * Returns the link to the change log.
     *
     * @return string The link to the change log.
     * @throws Exception
     */
    public function getChangelogLink(): string
    {
        throw new Exception('Not supported!');
    }

    /**
     * Return a data array with the most relevant information about this
     * component.
     *
     * @return stdClass Information about this component.
     * @throws Exception
     */
    public function getData(): stdClass
    {
        throw new Exception('Not supported!');
    }

    /**
     * Return the path to the release notes.
     *
     * @return string|bool The path to the release notes or false.
     */
    public function getReleaseNotesPath(): string|bool
    {
        return false;
    }

    /**
     * Return the dependency list for the component.
     *
     * @return DependencyList The dependency list.
     */
    public function getDependencyList()
    {
        return $this->_factory->createDependencyList($this);
    }

    /**
     * Return the path to a DOCS_ORIGIN file within the component.
     *
     * @return string|NULL The path name or NULL if there is no DOCS_ORIGIN file.
     */
    public function getDocumentOrigin(): ?string
    {
        return null;
    }

    /**
     * Update the package.xml file for this component.
     *
     * @param string $action  The action to perform. Either "update", "diff",
     *                        or "print".
     * @param array $options  Options for this operation.
     *
     * @throws Exception
     */
    public function updatePackage($action, $options): string
    {
        throw new Exception(
            'Updating the package.xml is not supported!'
        );
    }

    /**
     * Update the component changelog.
     *
     * @param string $log    The log entry.
     * @param array $options Options for the operation.
     *
     * @return string[] Output messages.
     * @throws Exception
     */
    public function changed($log, $options): array
    {
        throw new Exception(
            'Updating the change log is not supported!'
        );
    }

    /**
     * Timestamp the package.xml file with the current time.
     *
     * @param array $options Options for the operation.
     *
     * @return string The success message.
     * @throws Exception
     */
    public function timestamp($options): string
    {
        throw new Exception(
            'Timestamping is not supported!'
        );
    }

    /**
     * Add the next version to the package.xml.
     *
     * @param string $version           The new version number.
     * @param string $initial_note      The text for the initial note.
     * @param string $stability_api     The API stability for the next release.
     * @param string $stability_release The stability for the next release.
     * @param array $options            Options for the operation.
     *
     * @throws Exception
     */
    public function nextVersion(
        $version,
        $initial_note,
        $stability_api = null,
        $stability_release = null,
        $options = []
    ): string {
        throw new Exception(
            'Setting the next version is not supported!'
        );
    }

    /**
     * Replace the current sentinel.
     *
     * @param string $changes New version for the CHANGES file.
     * @param string $app     New version for the Application.php file.
     * @param array $options  Options for the operation.
     *
     * @return array<string>  The list of processed files.
     * @throws Exception
     */
    public function currentSentinel($changes, $app, $options): array
    {
        throw new Exception(
            'Modifying the sentinel is not supported!'
        );
    }

    /**
     * Tag the component.
     *
     * @param string $tag                      Tag name.
     * @param string $message                  Tag message.
     * @param HelperCommit $commit The commit helper.
     *
     * @throws Exception
     */
    public function tag(string $tag, string $message, HelperCommit $commit): string
    {
        throw new Exception(
            'Tagging is not supported!'
        );
    }

    /**
     * Identify the repository root.
     *
     * @param HelperRoot $helper The root helper.
     *
     * @throws Exception
     */
    public function repositoryRoot(HelperRoot $helper): string
    {
        throw new Exception(
            'Identifying the repository root is not supported!'
        );
    }

    /**
     * Install the channel of this component in the environment.
     *
     * @param PearEnvironment $env  The environment to install
     *                                          into.
     * @param array $options                    Install options.
     *
     * @throws Exception
     * @throws PearException
     */
    public function installChannel(
        PearEnvironment $env,
        $options = []
    ): void {
        $channel = $this->getChannel();
        if (!empty($channel)) {
            $env->provideChannel(
                $channel,
                $options,
                sprintf(' [required by %s]', $this->getName())
            );
        }
    }

    /**
     * Returns the directory of the component.
     *
     * @throws Exception If the component type has no local directory.
     */
    public function getComponentDirectory(): string
    {
        throw new Exception('This component type has no local directory.');
    }

    /**
     * Returns a file wrapper.
     *
     * @param string $file File wrapper to return.
     *
     * @throws Exception If the component type has no file wrappers.
     */
    public function getWrapper($file)
    {
        throw new Exception('This component type has no file wrappers.');
    }

    /**
     * Returns the .horde.yml wrapper.
     *
     * @throws Exception If the component type has no .horde.yml.
     */
    public function getHordeYml(): WrapperHordeYml
    {
        throw new Exception('This component type has no .horde.yml.');
    }

    /**
     * Return the factory.
     *
     * @return Factory The factory.
     */
    protected function getFactory()
    {
        return $this->_factory;
    }

    /**
     * Create the specified directory.
     *
     * @param string $destination The destination path.
     */
    protected function createDestination($destination)
    {
        if (!file_exists($destination)) {
            mkdir($destination, 0o700, true);
        }
    }

    /**
     * Return a PEAR package representation for the component.
     *
     * @return WrapperPackageXml The package representation.
     * @throws Exception
     */
    protected function getPackageXml(): WrapperPackageXml
    {
        throw new Exception('Not supported!');
    }

    /**
     * Derive the basic PEAR install options from the current option set.
     *
     * @param array $options The current options.
     *
     * @return array The installation options.
     */
    protected function getBaseInstallationOptions($options)
    {
        $installation_options = [];
        $installation_options['force'] = !empty($options['force']);
        $installation_options['nodeps'] = !empty($options['nodeps']);
        return $installation_options;
    }

    /**
     * Check if the library has a CI job.
     *
     * @return bool True if a CI job is defined.
     * @throws Exception
     */
    protected function _hasCi()
    {
        if ($this->getChannel() != 'pear.horde.org') {
            return false;
        }
        $httpClient = new Curl(
            new ResponseFactory(),
            new StreamFactory(),
            new Options(['request.timeout' => 15])
        );
        $client = new HordeClientWrapper(
            $httpClient,
            new RequestFactory(),
            new StreamFactory()
        );
        try {
            $response = $client->get('http://ci.horde.org/job/' . str_replace('Horde_', '', $this->getName() . '/api/json'));
        } catch (ClientException) {
            return false;
        }
        return $response->getStatusCode() != 404;
    }
}
