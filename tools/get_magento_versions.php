<?php

declare(strict_types=1);

class Repo
{
    protected const REPO_HOST = 'repo.magento.com';
    protected const REPO_URL = 'https://repo.magento.com/';
    protected const REPO_PACKAGES_FILENAME = 'packages.json';
    protected const CONNECT_TIMEOUT_SECONDS = 10;
    protected const TIMEOUT_SECONDS = 60;

    protected string $credentials = '';
    protected string $providersUrl = '';
    protected array $modules = [];

    public function __construct()
    {
        $this->credentials = $this->getCredentials();
        $this->modules = $this->getPackageVersionProviders();
    }

    public function getRequiredPackagesVersions(?string $requestedMagentoVersion = null, ?string $packageName = null): array
    {
        $versionMatch = $requestedMagentoVersion !== null
            ? '/^' . str_replace('.', '\.', $requestedMagentoVersion) . '/'
            : null;

        $magentoPackages = $this->getPackageInformation('magento/product-community-edition', $versionMatch);

        ksort($magentoPackages);

        $result = [];
        foreach ($magentoPackages as $magentoPackage) {
            $magentoVersion = $magentoPackage['version'];
            $result[$magentoVersion] = $packageName !== null
                ? $this->getMagentoRequiredPackage($magentoPackage['require'], $packageName)
                : $this->getMagentoRequiredPackages($magentoPackage['require']);
        }

        return $result;
    }

    protected function getMagentoRequiredPackage(array $require, string $packageName): array
    {
        if (!isset($require[$packageName])) {
            throw new \RuntimeException('Module not found.');
        }

        return [$packageName => $require[$packageName]];
    }

    protected function getMagentoRequiredPackages(array $require): array
    {
        ksort($require);
        return $require;
    }

    public function getPackageInformation(string $packageName, ?string $versionMatch = null): array
    {
        $module = $this->modules[$packageName] ?? null;
        if ($module === null) {
            throw new \RuntimeException('Module not found.');
        }

        $url = str_replace(['%package%', '%hash%'], [$packageName, $module['sha256']], $this->providersUrl);
        $versions = $this->getJsonDataFromRepo($url, gzipped: true)['packages'][$packageName];

        if ($versionMatch !== null) {
            $versions = array_filter(
                $versions,
                fn(string $version): bool => (bool) preg_match($versionMatch, $version),
                ARRAY_FILTER_USE_KEY
            );
        }

        return $versions;
    }

    protected function getPackageVersionProviders(): array
    {
        $packages = $this->getJsonDataFromRepo(self::REPO_PACKAGES_FILENAME);
        $this->providersUrl = trim($packages['providers-url'], '/');

        $modules = [];
        foreach ($packages['provider-includes'] as $urlScheme => $provider) {
            $url = str_replace('%hash%', $provider['sha256'], $urlScheme);
            $providers = $this->getJsonDataFromRepo($url);
            $modules = array_merge($modules, $providers['providers']);
        }

        return $modules;
    }

    protected function getJsonDataFromRepo(string $path, bool $gzipped = false): array
    {
        $output = $this->requestRepo($path);

        if ($gzipped) {
            $output = gzdecode($output);
        }

        $data = $output === false ? null : json_decode($output, associative: true);

        if (!is_array($data)) {
            throw new \RuntimeException(sprintf('%s%s returned a response that is not valid JSON.', self::REPO_URL, $path));
        }

        return $data;
    }

    protected function requestRepo(string $path): string
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => sprintf('%s%s', self::REPO_URL, $path),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => $this->credentials,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
        ]);

        $output = curl_exec($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        if ($output === false) {
            throw new \RuntimeException(sprintf('Request to %s%s failed: %s', self::REPO_URL, $path, $error));
        }

        if (in_array($statusCode, [401, 403], true)) {
            throw new \RuntimeException(sprintf('%s rejected the credentials (HTTP %d). Check your Magento Marketplace access keys.', self::REPO_HOST, $statusCode));
        }

        if ($statusCode !== 200) {
            throw new \RuntimeException(sprintf('Request to %s%s returned HTTP %d.', self::REPO_URL, $path, $statusCode));
        }

        return $output;
    }

    protected function getCredentials(): string
    {
        $username = (string)getenv('MAGENTO_REPO_USERNAME');
        $password = (string)getenv('MAGENTO_REPO_PASSWORD');

        if ($username !== '' && $password !== '') {
            return sprintf('%s:%s', $username, $password);
        }

        $credentials = $this->getCredentialsFromComposerAuth();

        if ($credentials !== null) {
            return $credentials;
        }

        throw new \RuntimeException(sprintf(
            'No credentials for %s found. Set MAGENTO_REPO_USERNAME and MAGENTO_REPO_PASSWORD, or add http-basic credentials for %s to Composer\'s auth.json.',
            self::REPO_HOST,
            self::REPO_HOST
        ));
    }

    protected function getCredentialsFromComposerAuth(): ?string
    {
        foreach ($this->getComposerAuthContents() as $authContent) {
            $auth = json_decode($authContent, associative: true);
            $httpBasic = is_array($auth) ? $auth['http-basic'][self::REPO_HOST] ?? null : null;

            if (isset($httpBasic['username'], $httpBasic['password'])) {
                return sprintf('%s:%s', $httpBasic['username'], $httpBasic['password']);
            }
        }

        return null;
    }

    protected function getComposerAuthContents(): array
    {
        $authContents = [];
        $composerAuth = (string)getenv('COMPOSER_AUTH');

        if ($composerAuth !== '') {
            $authContents[] = $composerAuth;
        }

        foreach ($this->getComposerAuthFilePaths() as $authFilePath) {
            if (is_readable($authFilePath)) {
                $authContents[] = (string)file_get_contents($authFilePath);
            }
        }

        return $authContents;
    }

    protected function getComposerAuthFilePaths(): array
    {
        $authFilePaths = [sprintf('%s/auth.json', getcwd())];
        $composerHome = (string)getenv('COMPOSER_HOME');
        $home = (string)getenv('HOME');

        if ($composerHome !== '') {
            $authFilePaths[] = sprintf('%s/auth.json', $composerHome);
        }

        if ($home !== '') {
            $authFilePaths[] = sprintf('%s/.composer/auth.json', $home);
            $authFilePaths[] = sprintf('%s/.config/composer/auth.json', $home);
        }

        return $authFilePaths;
    }
}

$requestedMagentoVersion = $argv[1] ?? null;
$packageName = $argv[2] ?? null;

if ($requestedMagentoVersion === null && $packageName === null) {
    exit('
        Sample usages:
        1.
            -> php vendor/creativestyle/magento-patches/tools/get_magento_versions.php "2.4.8-p1" "magento/module-customer"
            --- magento/product-community-edition [2.4.8-p1] ---
            magento/module-customer [103.0.8-p1]
        2.
            -> php vendor/creativestyle/magento-patches/tools/get_magento_versions.php "" "magento/module-review"
            --- magento/product-community-edition [0.42.0-beta7] ---
            magento/module-review [self.version]
            --- magento/product-community-edition [2.0.0] ---
            magento/module-review [100.0.2]
            ...
    ');
}

try {
    $repo = new Repo();
    $result = $repo->getRequiredPackagesVersions($requestedMagentoVersion, $packageName);
} catch (\RuntimeException $exception) {
    fwrite(STDERR, sprintf("%s\n", $exception->getMessage()));
    exit(1);
}

foreach ($result as $magentoVersion => $packages) {
    echo "--- magento/product-community-edition [$magentoVersion] ---\n";
    foreach ($packages as $name => $version) {
        echo "$name [$version]\n";
    }
}
