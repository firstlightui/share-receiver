<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver\Console;

use FirstlightUI\ShareReceiver\Build\AndroidShareTarget;
use FirstlightUI\ShareReceiver\Build\IosShareExtension;
use FirstlightUI\ShareReceiver\Build\ShareTargets;
use Native\Mobile\Plugins\Commands\NativePluginHookCommand;
use Native\Mobile\Support\PlistDocument;
use RuntimeException;

/**
 * The post_compile hook: registers the app as a share target, from config/share-receiver.php.
 *
 * Android gets the plugin's share activity in AndroidManifest.xml. iOS gets a share extension
 * target in the Xcode project and an App Group shared by the app and the extension, where the
 * inbox lives. Both native projects persist between builds, so every edit replaces its own
 * earlier output.
 */
final class CompileShareReceiverCommand extends NativePluginHookCommand
{
    protected $signature = 'nativephp:share-receiver:compile';

    protected $description = 'Register the app as a share target in the native project.';

    public function handle(): int
    {
        $config = config('share-receiver', []);
        $targets = ShareTargets::fromConfig(is_array($config) ? $config : []);

        if ($this->isIos()) {
            $this->writeIos($targets, is_array($config['ios'] ?? null) ? $config['ios'] : []);
        } elseif ($this->isAndroid()) {
            $path = $this->buildPath().'/app/src/main/AndroidManifest.xml';
            file_put_contents($path, AndroidShareTarget::manifest($this->read($path), $targets));
        }

        $this->components->twoColumnDetail('<fg=blue>Share receiver</>', 'share target for '.$this->platform());

        return self::SUCCESS;
    }

    /**
     * @param  array<mixed>  $ios
     */
    private function writeIos(ShareTargets $targets, array $ios): void
    {
        $build = $this->buildPath();
        $appId = $this->appId() !== '' ? $this->appId() : (string) config('nativephp.app_id');

        if ($appId === '') {
            throw new RuntimeException('share-receiver needs nativephp.app_id to name the iOS share extension.');
        }

        $suffix = is_string($ios['extension_suffix'] ?? null) && $ios['extension_suffix'] !== '' ? $ios['extension_suffix'] : 'share';
        $group = IosShareExtension::appGroup($appId, is_string($ios['app_group'] ?? null) ? $ios['app_group'] : null);
        $profile = is_string($ios['provisioning_profile'] ?? null) ? $ios['provisioning_profile'] : null;

        // The extension's sources: a folder Xcode compiles into the extension target only.
        $sources = $build.'/'.IosShareExtension::SOURCE_DIR;
        $this->delete($sources);
        $this->ensureDirectory($sources);

        foreach (glob($this->pluginPath().'/resources/ios/Extension/*.swift') ?: [] as $file) {
            copy($file, $sources.'/'.basename($file));
        }

        $plist = PlistDocument::fromXml('<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">'."\n"
            .'<plist version="1.0">'."\n<dict>\n</dict>\n</plist>\n");

        foreach (IosShareExtension::infoPlist($targets, $group, (string) config('app.name'), $this->openUrl($targets)) as $key => $value) {
            $plist->set($key, $value);
        }

        file_put_contents($build.'/'.IosShareExtension::INFO_PLIST, $plist->toXml());
        file_put_contents($build.'/'.IosShareExtension::ENTITLEMENTS, IosShareExtension::entitlements($group));

        $entitlements = $build.'/NativePHP/NativePHP.entitlements';
        $current = is_file($entitlements) ? $this->read($entitlements) : IosShareExtension::entitlements($group);
        file_put_contents($entitlements, IosShareExtension::appEntitlements($current, $group));

        // The device and simulator targets read separate plists. The app finds the inbox here.
        foreach (['/NativePHP/Info.plist', '/NativePHP-simulator-Info.plist'] as $relative) {
            if (is_file($build.$relative)) {
                $appPlist = PlistDocument::fromXml($this->read($build.$relative));
                $appPlist->set('FirstlightShareReceiverAppGroup', $group);
                file_put_contents($build.$relative, $appPlist->toXml());
            }
        }

        $pbxproj = $build.'/NativePHP.xcodeproj/project.pbxproj';
        file_put_contents($pbxproj, IosShareExtension::pbxproj(
            $this->read($pbxproj),
            IosShareExtension::bundleId($appId, $suffix),
            $profile,
        ));
    }

    /**
     * The link the iOS extension opens after a share, through the app's custom URL scheme.
     */
    private function openUrl(ShareTargets $targets): ?string
    {
        if ($targets->open === null) {
            return null;
        }

        $scheme = config('nativephp.deeplink_scheme');

        if (! is_string($scheme) || $scheme === '') {
            $this->components->warn('share-receiver.open needs nativephp.deeplink_scheme on iOS; the iOS share sheet will not open the app.');

            return null;
        }

        // NativePHP's deep-link router reads a custom scheme's host as the first path segment.
        return $scheme.'://'.substr($targets->open, 1);
    }

    private function read(string $path): string
    {
        $contents = is_file($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new RuntimeException("share-receiver could not read {$path}.");
        }

        return $contents;
    }
}
