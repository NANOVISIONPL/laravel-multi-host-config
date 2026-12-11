<?php

namespace Nanovision\MultiHostConfig;

use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Nanovision\SignedCache\SignedCache;
use RuntimeException;
use Dotenv\Dotenv;
use \Symfony\Component\Filesystem\Filesystem;
use \Symfony\Component\Filesystem\Exception\IOExceptionInterface;

class Setup
{
    private const VALIDATED_ADMIN_ALLOWED_KEYS = [
        'APP_NAME' => true,
        'CSP_REPORT_ONLY' => true,
        'DEBUGBAR_THEME' => true,
        'APP_ENV' => true,
        'APP_DEBUG' => true,
    ];

    public $rootDir;
    public $relativeCacheDir;
    public $host;
    public $cacheDisabled;
    public $configCachePath;

    private static ?array $originalPhpEnv = null;
    private static ?array $originalProcessEnv = null;
    private static array $hostConfigurations = [];
    private static array $localEnvByRoot = [];
    private static bool $rebuildingCache = false;

    private string $rebuildMarkerPath;

    public function isRebuildRequire(Application $app): bool
    {
        return !$app->runningInConsole() && !self::$rebuildingCache
            && (!is_file($this->rebuildMarkerPath) || !is_file($this->configCachePath));
    }

    public function rebuildCache(Application $app): void
    {
        $this->withCacheLock(function () use ($app): void {
            clearstatcache();
            if (!$this->isRebuildRequire($app)) {
                return;
            }

            $fullRebuild = !is_file($this->rebuildMarkerPath);
            $commands = ['config:cache'];
            if ($fullRebuild) {
                if (!$this->cacheDisabled) {
                    array_push($commands, 'route:cache', 'view:cache', 'event:cache');
                }
                if (!is_link($app->publicPath('storage'))) {
                    $commands[] = 'storage:link';
                }
            }

            self::$rebuildingCache = true;
            try {
                $kernel = $app->make(ConsoleKernel::class);
                foreach ($commands as $command) {
                    try {
                        if ($kernel->call($command) !== 0) {
                            throw new RuntimeException("Cache command failed: {$command}");
                        }
                    } finally {
                        // Cache commands can bootstrap a fresh application in the same PHP process.
                        Container::setInstance($app);
                        Facade::clearResolvedInstances();
                        Facade::setFacadeApplication($app);
                    }
                }

                if ($fullRebuild) {
                    (new Filesystem())->dumpFile($this->rebuildMarkerPath, '<?php return true;');
                }
            } finally {
                self::$rebuildingCache = false;
            }
        }, LOCK_EX | LOCK_NB);
    }

    private function withCacheLock(callable $operation, int $mode): void
    {
        $cacheDir = dirname($this->configCachePath);
        // /cleanup leaves the lock file in place.
        $lock = fopen($cacheDir . '/.rebuild.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Unable to open the cache rebuild lock.');
        }

        try {
            if (flock($lock, $mode)) {
                $operation();
            } elseif ($mode === LOCK_EX) {
                throw new RuntimeException('Unable to acquire the cache rebuild lock.');
            }
        } finally {
            fclose($lock);
        }
    }

    function checkInitFoldersExists()
    {
        $slash = DIRECTORY_SEPARATOR;
        $sourceFolder = "$this->rootDir{$slash}resources{$slash}init";
        $destinationFolder = $this->rootDir;
        $filesystem = new Filesystem();

        try {
            if (!$filesystem->exists($destinationFolder)) {
                $filesystem->mkdir($destinationFolder);
                $filesystem->mirror($sourceFolder, $destinationFolder);
            }
        } catch (IOExceptionInterface $exception) {
            exit("Błąd podczas kopiowania plików: " . $exception->getMessage());
        }
    }

    function cleanup()
    {
        $this->checkInitFoldersExists();
        $cacheDir = dirname($this->configCachePath);
        if (file_exists($cacheDir)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($cacheDir, \RecursiveDirectoryIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($iterator as $fileInfo) {
                $filePath = $fileInfo->getPathname();
                if ($fileInfo->isFile() && (stripos($filePath, 'cache') !== false) && (stripos($filePath, '.php') !== false)) {
                    unlink($filePath);
                }
            }
        }
        $slash = DIRECTORY_SEPARATOR;
        $storageDir = $this->rootDir . $slash . 'storage';
        if (file_exists($storageDir)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($storageDir, \RecursiveDirectoryIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($iterator as $fileInfo) {
                $filePath = $fileInfo->getPathname();
                if (!isset($_GET['sess']) && str_contains($filePath, $slash . 'sessions' . $slash)) {
                    continue;
                }

                if ($fileInfo->isFile()) {
                    if ((preg_match('/\b(framework|debugbar|logs)\b/i', $filePath) && preg_match('/\b(\.php|\.json|sessions)\b/i', $filePath)) ||  preg_match('#storage/framework/cache/data/[0-9a-f]{2}/[0-9a-f]{2}/[0-9a-f]{40}$#i', $filePath)) {
                        unlink($filePath);
                    }
                }
            }
        }
    }

    public static function detectHost(string $rootDirectory): ?string
    {
        $host = self::environmentHost()
            ?: strtolower(trim($_SERVER['HTTP_HOST'] ?? ''))
            ?: self::autodetectHost($rootDirectory);

        if ($host !== null) {
            return $host;
        }

        $localEnv = self::loadLocalEnv($rootDirectory);
        $urlHost = parse_url($localEnv['APP_URL'] ?? '', PHP_URL_HOST);

        return is_string($urlHost) ? strtolower($urlHost) : null;
    }

    private static function environmentHost(): string
    {
        $processEnv = array_change_key_case(getenv(), CASE_UPPER);
        $phpEnv = array_change_key_case($_ENV, CASE_UPPER);

        return strtolower(trim($processEnv['HOST'] ?? '') ?: trim($phpEnv['HOST'] ?? ''));
    }

    public static function hostConfiguration(string $rootDirectory, string $host): ?array
    {
        $host = strtolower(trim($host));
        $path = self::resolveConfigHostFilePath($rootDirectory, $host);

        if ($path === null) {
            return null;
        }

        return self::$hostConfigurations[$path][$host] ??= require $path;
    }

    public static function resolveConfigHostFilePath(string $rootDirectory, string $host): ?string
    {
        if (!preg_match('/\A([a-z0-9]+(?:[.-][a-z0-9]+)*)(?::[0-9]+)?\z/', $host, $parts)) {
            return null;
        }

        $path = $rootDirectory . '/config/hosts/' . $parts[1] . '.php.inc';

        return is_file($path) ? $path : null;
    }

    private static function autodetectHost(string $rootDirectory): ?string
    {
        $dirs = array_reverse(explode(DIRECTORY_SEPARATOR, str_replace('/', DIRECTORY_SEPARATOR, $rootDirectory)));
        $dirs[] = 'localhost';
        foreach ($dirs as $dir) {
            $host = strtolower($dir);
            if (self::resolveConfigHostFilePath($rootDirectory, $host) !== null) {
                return $host;
            }
        }

        return null;
    }

    private static function normalizeEnvironment(array $values): array
    {
        return array_change_key_case($values, CASE_UPPER);
    }

    private static function loadLocalEnv(string $rootDirectory): array
    {
        return self::$localEnvByRoot[$rootDirectory]
            ??= Dotenv::createArrayBacked($rootDirectory)->safeLoad();
    }

    private function setLocalEnv(string $key, mixed $value): string
    {
        $value = match ($value) {
            true => 'true',
            false => 'false',
            null => 'null',
            default => (string) $value,
        };

        putenv("$key=$value");
        $_ENV[$key] = $_SERVER[$key] = $value;

        return $value;
    }

    function __construct(string $rootDirectory)
    {
        $this->rootDir = $rootDirectory;
        $slash = DIRECTORY_SEPARATOR;
        $this->relativeCacheDir = "bootstrap{$slash}cache";

        $httpHost = self::detectHost($this->rootDir);
        if ($httpHost === null || !preg_match('/\A([a-z0-9]+(?:[.-][a-z0-9]+)*)(?::[0-9]+)?\z/', $httpHost, $hostParts)) {
            throw new RuntimeException('Invalid or missing HOST.');
        }
        $this->host = $hostParts[1];

        self::$originalPhpEnv ??= self::normalizeEnvironment($_ENV);
        self::$originalProcessEnv ??= self::normalizeEnvironment(getenv());
        $config = array_replace(
            self::normalizeEnvironment(self::loadLocalEnv($this->rootDir)),
            self::normalizeEnvironment(self::hostConfiguration($this->rootDir, $httpHost) ?? []),
        );
        $config = array_replace(
            $config,
            array_intersect_key(self::$originalPhpEnv, $config),
            array_intersect_key(self::$originalProcessEnv, $config),
        );

        $this->cacheDisabled = filter_var($config['CACHE_DISABLED'] ?? false, FILTER_VALIDATE_BOOLEAN);
        foreach ($config as $key => $value) {
            $config[$key] = $this->setLocalEnv($key, $value);
        }

        $this->setLocalEnv('HOST', $httpHost);

        $isCleanup = str_contains($_SERVER['REQUEST_URI'] ?? '', '/cleanup');
        $settings = require __DIR__ . '/../config/laravel-multi-host-config.php';
        $settingsPath = $this->rootDir . '/config/laravel-multi-host-config.php';
        if (is_file($settingsPath)) {
            $settings = array_replace($settings, require $settingsPath);
        }
        $cookieName = $settings['cookie_name'];

        $hasValidAdminToolsCookie = SignedCache::check($cookieName);
        if (!$isCleanup && $hasValidAdminToolsCookie) {
            $data = self::normalizeEnvironment(SignedCache::data($cookieName) ?? []);
            $data = array_intersect_key($data, $config, self::VALIDATED_ADMIN_ALLOWED_KEYS);

            foreach ($data as $key => $value) {
                if ((!is_scalar($value) && $value !== null) || (is_string($value) && str_contains($value, "\0"))) {
                    continue;
                }

                $config[$key] = $this->setLocalEnv($key, $value);
            }
        }

        $cacheConfig = $config;
        ksort($cacheConfig, SORT_STRING);
        $configHash = substr(hash('sha256', serialize($cacheConfig)), 0, 12);

        $cacheEnvironment = $config['APP_ENV'] ?? 'default';
        if (!preg_match('/\A[a-zA-Z0-9_-]{1,48}\z/', $cacheEnvironment)) {
            $cacheEnvironment = 'env-' . substr(hash('sha256', $cacheEnvironment), 0, 12);
        }
        $cachePrefix = "{$this->relativeCacheDir}{$slash}{$this->host}.{$cacheEnvironment}";
        $this->rebuildMarkerPath = "{$this->rootDir}{$slash}{$cachePrefix}.ready.php";
        foreach (['config', 'services', 'packages', 'routes', 'events'] as $cacheKey) {
            $name = strtoupper("APP_{$cacheKey}_CACHE");
            $suffix = $cacheKey === 'config' ? ".{$configHash}" : '';
            $this->setLocalEnv($name, "{$cachePrefix}.{$cacheKey}{$suffix}.php");
        }
        $this->configCachePath = "{$this->rootDir}{$slash}{$_ENV['APP_CONFIG_CACHE']}";
        (new Filesystem())->mkdir(dirname($this->configCachePath));

        if ($isCleanup) {
            if (!$hasValidAdminToolsCookie) {
                http_response_code(404);
                exit;
            }

            $this->withCacheLock($this->cleanup(...), LOCK_EX);
            header('Location: /' . explode('/cleanup', $_SERVER['REQUEST_URI'])[0]);
            exit;
        }
    }
}
