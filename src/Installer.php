<?php
# src/Installer.php
namespace Scon;

# Post-install script for composer — downloads pre-built native extension
# Falls back gracefully if platform unsupported or download fails

class Installer {

    private const GITHUB_RELEASE_URL = 'https://github.com/QuijoteShin/scon-php/releases/download';
    private const EXT_FILENAME = 'scon.so';
    private const VERSION = '1.0.1';

    public static function install(): void {
        $log = function(string $msg): void {
            echo "[scon-installer] $msg" . PHP_EOL;
        };

        $os = PHP_OS_FAMILY;
        $arch = php_uname('m');
        $phpVersion = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;

        $log("Platform: $os $arch, PHP $phpVersion");

        if ($os !== 'Linux') {
            $log("Native extension only available for Linux. Using pure PHP.");
            return;
        }

        if (!in_array($arch, ['x86_64', 'aarch64'])) {
            $log("Unsupported architecture: $arch. Using pure PHP.");
            return;
        }

        $tag = 'v' . self::VERSION;
        $asset = "scon-php-ext-php{$phpVersion}-linux-{$arch}.so";
        $url = self::GITHUB_RELEASE_URL . "/$tag/$asset";
        $log("Downloading: $url");

        $extDir = self::getExtensionDir();
        if (!$extDir) {
            $log("Could not determine PHP extension directory. Using pure PHP.");
            return;
        }

        $targetPath = $extDir . '/' . self::EXT_FILENAME;
        $log("Target: $targetPath");

        $tmpFile = tempnam(sys_get_temp_dir(), 'scon_');
        $content = @file_get_contents($url);

        if ($content === false) {
            $log("Download failed. Pre-built binary may not exist for PHP $phpVersion $arch.");
            $log("Using pure PHP. To build from source: cd vendor/scon/scon/ext && cargo build --release");
            @unlink($tmpFile);
            return;
        }

        file_put_contents($tmpFile, $content);
        $log("Downloaded " . strlen($content) . " bytes");

        # Verify it's a valid ELF binary
        if (substr($content, 0, 4) !== "\x7fELF") {
            $log("Downloaded file is not a valid ELF binary. Skipping.");
            @unlink($tmpFile);
            return;
        }

        # Try to copy to extension dir (may need elevated permissions)
        if (@copy($tmpFile, $targetPath)) {
            @chmod($targetPath, 0755);
            $log("Installed to $targetPath");
            $log("Enable with: echo 'extension=" . self::EXT_FILENAME . "' | sudo tee /etc/php/$phpVersion/mods-available/scon.ini && sudo phpenmod scon");
        } else {
            # Fallback: install to vendor directory
            $vendorPath = dirname(__DIR__) . '/' . self::EXT_FILENAME;
            if (copy($tmpFile, $vendorPath)) {
                @chmod($vendorPath, 0755);
                $log("No write access to $extDir");
                $log("Saved to $vendorPath");
                $log("Load manually: php -d extension=$vendorPath");
            } else {
                $log("Could not write extension file. Using pure PHP.");
            }
        }

        @unlink($tmpFile);
        $log("Done. Scon::isAccelerated() will return true when extension is loaded.");
    }

    private static function getExtensionDir(): ?string {
        $dir = PHP_EXTENSION_DIR;
        if ($dir && is_dir($dir)) {
            return $dir;
        }
        return null;
    }
}
