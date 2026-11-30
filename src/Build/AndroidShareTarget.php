<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver\Build;

use RuntimeException;

/**
 * Registers the plugin's share activity in AndroidManifest.xml, with an intent filter for each
 * accepted type. The manifest persists between builds, so the block is replaced, never appended.
 */
final class AndroidShareTarget
{
    public const string ACTIVITY = 'dev.firstlightui.plugins.share_receiver.ShareReceiverActivity';

    private const string MARKER = '<!-- firstlightui/share-receiver -->';

    public static function manifest(string $manifest, ShareTargets $targets): string
    {
        $manifest = (string) preg_replace('/\n?[ \t]*'.preg_quote(self::MARKER, '/').'.*?'.preg_quote(self::MARKER, '/').'/s', '', $manifest);

        $types = $targets->fileTypes;

        // Links and text arrive as text/plain, with the content in EXTRA_TEXT.
        if (($targets->urls || $targets->text) && ! $targets->acceptsAnyFile()) {
            $types[] = 'text/plain';
        }

        $filters = '';

        foreach (array_unique($types) as $type) {
            foreach (['android.intent.action.SEND', 'android.intent.action.SEND_MULTIPLE'] as $action) {
                // Several links or texts never come as one multiple share, only files do.
                if ($action === 'android.intent.action.SEND_MULTIPLE' && $type === 'text/plain' && ! in_array('text/plain', $targets->fileTypes, true)) {
                    continue;
                }

                $filters .= "\n            <intent-filter>"
                    ."\n                <action android:name=\"{$action}\" />"
                    ."\n                <category android:name=\"android.intent.category.DEFAULT\" />"
                    ."\n                <data android:mimeType=\"{$type}\" />"
                    ."\n            </intent-filter>";
            }
        }

        $meta = fn (string $name, string $value) => "\n            <meta-data android:name=\"dev.firstlightui.share_receiver.{$name}\" android:value=\"".htmlspecialchars($value, ENT_XML1 | ENT_QUOTES).'" />';

        // Not singleTask: each share is its own short-lived activity, so two shares in quick
        // succession can't overwrite each other's intent.
        $block = "\n        ".self::MARKER
            ."\n        <activity"
            ."\n            android:name=\"".self::ACTIVITY.'"'
            ."\n            android:exported=\"true\""
            ."\n            android:taskAffinity=\"\""
            ."\n            android:excludeFromRecents=\"true\""
            ."\n            android:noHistory=\"true\""
            ."\n            android:theme=\"@android:style/Theme.Translucent.NoTitleBar\">"
            .$filters
            .$meta('files', $targets->fileTypes === [] ? '' : implode(',', $targets->fileTypes))
            .$meta('urls', $targets->urls ? 'true' : 'false')
            .$meta('text', $targets->text ? 'true' : 'false')
            .$meta('max_items', (string) $targets->maxItems)
            .$meta('open', $targets->open ?? '')
            ."\n        </activity>"
            ."\n        ".self::MARKER;

        $pattern = '/(\n?[ \t]*<\/application>)/';

        if (preg_match($pattern, $manifest) !== 1) {
            throw new RuntimeException('share-receiver could not find </application> in AndroidManifest.xml.');
        }

        return (string) preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $block).'$1', $manifest, 1);
    }
}
