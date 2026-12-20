<?php

/**
 * The Components:: class is the entry point for the various component actions
 * provided by the package.
 *
 * @category Horde
 * @package  Components
 * @author   Gunnar Wrobel <wrobel@pardus.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

namespace Horde\Components;

use Horde\Argv\Option;
use Horde\Cli\Modular\ModularCli;
use Horde\Components\Component\Identify;
use Horde\Components\ConfigProvider\BuiltinConfigProvider;
use Horde\Components\ConfigProvider\CliConfigProvider;
use Horde\Components\ConfigProvider\ConfigProvider;
use Horde\Components\ConfigProvider\EffectiveConfigProvider;
use Horde\Components\ConfigProvider\EnvironmentConfigProvider;
use Horde\Components\ConfigProvider\PhpConfigFileProvider;
use Horde\Components\ConfigProvider\ConfigProviderFactory;
use Horde\Components\Module;
use Horde\Injector\TopLevel;
use Horde\Injector\Injector;
use Horde\EventDispatcher\EventDispatcher;
use Horde\EventDispatcher\SimpleListenerProvider;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Horde\Components\Cli\ModuleProvider;
use Horde\Cli\Cli;
use Horde\Cli\Modular\Modules;
use Horde\Cli\Modular\ParserProvider;
use Horde\Components\Application\ShellEnvironment;
use Horde\Components\RuntimeContext\DefaultConfigFilePath;
use Horde_Argv_Parser;
// For Github API Client
use Horde\Http\Client\Options;
use Horde\Http\Client\Curl as CurlClient;
use Horde\Http\StreamFactory;
use Horde\Http\RequestFactory;
use Horde\Http\ResponseFactory;
use Horde\GithubApiClient\GithubApiClient;
use Horde\GithubApiClient\GithubApiConfig;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Horde_Cli_Modular;

/**
 * The Components:: class is the entry point for the various component actions
 * provided by the package.
 *
 * Copyright 2010-2026 Horde LLC (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @category Horde
 * @package  Components
 * @author   Gunnar Wrobel <wrobel@pardus.de>
 * @license  http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */
class Components
{
    final public const ERROR_NO_COMPONENT = 'You are neither in a component directory nor specified it as the first argument!';

    final public const ERROR_NO_ACTION = 'You did not specify an action!';

    final public const ERROR_NO_ACTION_OR_COMPONENT = '"%s" specifies neither an action nor a component directory!';

    /**
     * The main entry point for the application.
     *
     * @param array $parameters A list of named configuration parameters.
     * <pre>
     * 'cli'        - (array)  CLI configuration parameters.
     *   'parser'   - (array)  Parser configuration parameters.
     *     'class'  - (string) The class name of the parser to use.
     * </pre>
     */
    public static function main(array $parameters = []): void
    {
        self::ensureAccessibleWorkingDirectory();

        // Setup the event system
        $provider = new SimpleListenerProvider();
        $dispatcher = new EventDispatcher($provider);
        // Setup the DI system and feed the container - whatever needs the event system will get it
        $injector = new Dependencies\Injector(new TopLevel());
        $injector->setInstance(EventDispatcherInterface::class, $dispatcher);
        $injector->setInstance(ListenerProviderInterface::class, $provider);
        $injector->setInstance(ArgvWrapper::class, ArgvWrapper::fromGlobal());
        $app = new Components($injector, $parameters);
    }

    private static function ensureAccessibleWorkingDirectory(): void
    {
        $cwd = getcwd();
        if ($cwd !== false && is_dir($cwd) && is_readable($cwd)) {
            return;
        }

        $fallback = getenv('HOME');
        if (!is_string($fallback) || !is_dir($fallback) || !is_readable($fallback)) {
            $fallback = '/tmp';
        }
        @chdir($fallback);
    }

    public function __construct(Injector $injector, $parameters)
    {
        /**
         * Early init
         * - Save the environment,
         * - Find the config file, if any
         * - Find out if we know the component by env, cwd or first argument
         */
        $environmentConfig = new EnvironmentConfigProvider(getenv());
        $shellEnv = ShellEnvironment::fromGetEnv();
        $injector->setInstance(DefaultConfigFilePath::class, new DefaultConfigFilePath($shellEnv));
        $injector->setInstance(EnvironmentConfigProvider::class, $environmentConfig);
        $injector->setInstance(BuiltinConfigProvider::class, new BuiltinConfigProvider(
            [
                'checkout.dir' => $environmentConfig->hasSetting('HORDE_GIT_DIR')
                    ? $environmentConfig->getSetting('HORDE_GIT_DIR')
                    : ($environmentConfig->hasSetting('HOME')
                        ? $environmentConfig->getSetting('HOME') . '/git'
                        : '/srv/git'),
                'install.dir' => $environmentConfig->hasSetting('HORDE_INSTALL_DIR')
                    ? $environmentConfig->getSetting('HORDE_INSTALL_DIR')
                    : ($environmentConfig->hasSetting('HOME')
                        ? $environmentConfig->getSetting('HOME') . '/www/horde-dev'
                        : '/srv/www/horde-dev'),
                'repo.org' => 'horde',
                'scm.domain' => 'https://github.com',
                'scm.type' => 'github',
            ]
        ));
        $finder = $injector->get(ConfigFileFinder::class);
        $configFileLocation = $finder->find();
        $phpConfig = new PhpConfigFileProvider($configFileLocation);
        $injector->setInstance(PhpConfigFileProvider::class, $phpConfig);

        // Check for legacy config file (config/conf.php)
        $legacyConfigPath = dirname(__DIR__) . '/config/conf.php';
        $legacyConfig = null;
        if (file_exists($legacyConfigPath) && is_readable($legacyConfigPath)) {
            $legacyConfig = new PhpConfigFileProvider($legacyConfigPath);
        }

        // Set up ConfigProviderFactory with all layers
        // Note: CLI provider will be added in _prepareModular after parser is ready
        $configFactory = new ConfigProviderFactory(
            $environmentConfig,
            $phpConfig,
            $legacyConfig,
            $injector->get(BuiltinConfigProvider::class),
            null  // CLI provider added later
        );
        $injector->setInstance(ConfigProviderFactory::class, $configFactory);

        Dependencies\Injector::registerAppDependencies($injector);
        // Identify if we are in a component dir or have provided one with variable
        $modular = self::_prepareModular($injector, $parameters);
        // If we don't do this, help introspection is broken.
        $injector->setInstance(ModularCli::class, $modular);

        // NOW that parser is ready, we can create CliConfigProvider and update factory
        $parser = $modular->getParser();

        // Add global options that aren't module-specific
        $parser->addOption(
            new Option(
                '-P',
                '--pretend',
                '--dry-run',
                ['action' => 'store_true', 'help' => 'Just pretend and indicate what would be done rather than performing the action. `--dry-run` is accepted as an alias.']
            )
        );
        $parser->addOption(
            new Option(
                '-c',
                '--component',
                ['action' => 'store', 'help' => 'Specify component name to operate on (e.g., "Data" or "horde/Data").']
            )
        );
        // Highest-precedence override for the branch-role map file. The
        // dotted dest lands it on the same setting key as the
        // branches.roles_file config option, so CliConfigProvider surfaces
        // it above env/user-config/builtin.
        $parser->addOption(
            new Option(
                '--branches-file',
                [
                    'action' => 'store',
                    'dest' => 'branches.roles_file',
                    'help' => 'Path to a custom branch-role map YAML (overrides the branches.roles_file config setting and the bundled default).',
                ]
            )
        );
        // Global --force: downgrades policy/overwrite guards to warnings and
        // proceeds. Shared by several commands (e.g. ci init file overwrite,
        // release branch-policy violations). Declared once here to avoid
        // per-module option-string conflicts in the merged parser.
        $parser->addOption(
            new Option(
                '--force',
                '--allow-policy-violation',
                [
                    'action' => 'store_true',
                    'dest' => 'force',
                    'help' => 'Proceed despite guard checks (overwrite existing files, release branch-policy violations). `--allow-policy-violation` is an alias.',
                ]
            )
        );

        [$parsedOptions, $parsedArgs] = $parser->parseArgs();

        // Convert Horde\Argv\Values object to array
        $optionsArray = [];
        foreach ($parsedOptions as $key => $value) {
            $optionsArray[$key] = $value;
        }

        $cliProvider = new CliConfigProvider($optionsArray);

        // Create new factory WITH CLI provider
        $configFactoryWithCli = new ConfigProviderFactory(
            $environmentConfig,
            $phpConfig,
            $legacyConfig,
            $injector->get(BuiltinConfigProvider::class),
            $cliProvider  // NOW we have CLI options!
        );
        // Replace the old factory
        $injector->setInstance(ConfigProviderFactory::class, $configFactoryWithCli);

        // Get ConfigProvider and register it
        $configProvider = $configFactoryWithCli->createDefault();
        $injector->setInstance(ConfigProvider::class, $configProvider);
        $injector->setInstance(EffectiveConfigProvider::class, $configProvider);

        // Store parsed options for Output factory
        $injector->setInstance('parsed_options', $optionsArray);

        // Identify component if working in a component directory
        $component = null;
        $componentPath = null;
        try {
            $identify = $injector->getInstance(Identify::class);
            [$component, $componentPath, $parsedArgs] = $identify->identifyComponent(
                $parsedArgs,  // Pass by reference, will be modified
                getcwd()
            );
        } catch (\Exception $e) {
            // No component in current directory - that's fine for many commands
        }

        /**
         * By this point the modular CLI is setup to cycle through "handle"
         */
        try {
            $ran = false;
            foreach (clone $modular->getModules() as $module) {
                $ran |= $module->handle($optionsArray, $parsedArgs, $component);
            }
        } catch (Exception $e) {
            $injector->getInstance(Output::class)->fail($e);
            // Module::handle() bool reports "did I match" only. Failure is
            // reported by throwing an exception; its code drives the process
            // exit code (0 is normalized to 1 since success-via-throw is a
            // contradiction).
            $code = $e->getCode();
            exit(is_int($code) && $code !== 0 ? $code : 1);
        }

        if (!$ran) {
            // Show brief help instead of parser error
            $helpModule = null;
            foreach ($modular->getModules() as $module) {
                if ($module instanceof Module\Help) {
                    $helpModule = $module;
                    break;
                }
            }
            if ($helpModule) {
                $helpModule->showBriefHelp();
            } else {
                $modular->getParser()->parserError(self::ERROR_NO_ACTION);
            }
        }
    }


    protected static function _prepareModular(
        Dependencies|Injector $injector,
        array $parameters = []
    ): ModularCli {
        // TODO: Externalize to avoid non-code in a code file and to remove indention
        $usage = '[options] [ACTION] [ARGUMENTS]

ACTION

Selects the action to perform. Most actions can also be selected with an option switch.

This is a list of available actions (use "help ACTION" to get additional information on the specified ACTION):

';


        $cli = new Cli();
        $moduleProvider = new ModuleProvider($injector);
        $modules = $moduleProvider->getModules();
        $parserProvider = new ParserProvider();
        $injector->setInstance(ParserProvider::class, $parserProvider);
        // Do we really want this here?
        $modularCli = new ModularCli($cli, $modules, $parserProvider, $usage);
        $parser = $modularCli->getParser();
        $parser->ignoreUnknownArgs = true;
        $parser->allowUnknownArgs = true;
        $injector->setInstance(Horde_Argv_Parser::class, $parser);

        // HTTP/PSR-17 factories
        $streamFactory = new StreamFactory();
        $responseFactory = new ResponseFactory();
        $requestFactory = new RequestFactory();

        $injector->setInstance(StreamFactoryInterface::class, $streamFactory);
        $injector->setInstance(RequestFactoryInterface::class, $requestFactory);
        // Build the HTTP Options as a shared instance so subsystems that
        // need a longer per-call timeout (release-asset upload of a 4 MB
        // phar in particular) can mutate it via setOption() rather than
        // having to construct a parallel CurlClient.
        $httpOptions = new Options();
        $injector->setInstance(Options::class, $httpOptions);
        $injector->setInstance(ClientInterface::class, new CurlClient($responseFactory, $streamFactory, $httpOptions));

        // GithubApiConfig (endpoint/accessToken) is resolved lazily via
        // AuthenticationFactory::createConfig(), which honors the
        // documented GitHub App > GITHUB_TOKEN env var > github.token
        // config precedence - the same precedence already used by the
        // `status` command - instead of only ever considering
        // GITHUB_TOKEN/github.token as before. Bound with bindFactory
        // (not setInstance) so the possible GitHub App JWT/installation
        // token exchange only happens once something actually needs
        // GitHub auth (e.g. github-clone-org, PR/release creation), not
        // on every CLI invocation; the injector caches the resolved
        // instance for the rest of the process either way.
        $injector->bindFactory(GithubApiConfig::class, Dependencies\GithubApiConfigFactory::class, '__invoke');
        return $modularCli;
    }

    /**
     * The main entry point for the application.
     *
     * @param array $parameters A list of named configuration parameters.
     *
     * @return Dependencies The dependency handler.
     */
    protected static function _prepareDependencies($parameters)
    {
        if (isset($parameters['dependencies'])
            && $parameters['dependencies'] instanceof Dependencies) {
            return $parameters['dependencies'];
        } else {
            return new Injector(new TopLevel());
        }
    }

    /**
     * Provide a list of available action arguments.
     */
    protected static function _getActionArguments(Horde_Cli_Modular $modular): array
    {
        $actions = [];
        foreach ($modular->getModules() as $module) {
            /** @var Module $moduleInstance */
            $moduleInstance = $modular->getProvider()->getModule($module);
            $actions = array_merge($actions, $moduleInstance->getActions());
        }
        return ['list' => $actions, 'missing_argument' => ['help']];
    }
}
