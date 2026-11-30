<?php

use FirstlightUI\ShareReceiver\Build\AndroidShareTarget;
use FirstlightUI\ShareReceiver\Build\IosShareExtension;
use FirstlightUI\ShareReceiver\Build\ShareTargets;

function nativephpResource(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/vendor/nativephp/mobile/resources/'.$path);
}

it('registers the share activity for each accepted type, replacing its earlier block', function () {
    $targets = ShareTargets::fromConfig([
        'accept' => ['files' => ['image/*', 'application/pdf'], 'urls' => true, 'text' => false],
        'max_items' => 5,
        'open' => '/inbox',
    ]);

    $original = nativephpResource('androidstudio/app/src/main/AndroidManifest.xml');
    $once = AndroidShareTarget::manifest($original, $targets);

    expect(AndroidShareTarget::manifest($once, $targets))->toBe($once)
        ->and(substr_count($once, AndroidShareTarget::ACTIVITY))->toBe(1)
        ->and($once)->toContain('<data android:mimeType="application/pdf" />')
        ->and($once)->toContain('android:value="/inbox"')
        ->and(simplexml_load_string($once))->not->toBeFalse();

    // Links come as text/plain, and only one at a time.
    expect(substr_count($once, 'android:mimeType="text/plain"'))->toBe(1)
        ->and(substr_count($once, 'android.intent.action.SEND_MULTIPLE'))->toBe(2);
});

it('adds the share extension to NativePHP\'s Xcode project and takes it out again', function () {
    $original = nativephpResource('xcode/NativePHP.xcodeproj/project.pbxproj');

    $once = IosShareExtension::pbxproj($original, 'com.example.app.share', 'Example Share Profile');

    expect(IosShareExtension::pbxproj($once, 'com.example.app.share', 'Example Share Profile'))->toBe($once)
        ->and(IosShareExtension::strip($once))->toBe($original)
        ->and($once)->toContain('productType = "com.apple.product-type.app-extension";')
        ->and($once)->toContain('PRODUCT_BUNDLE_IDENTIFIER = com.example.app.share;')
        ->and($once)->toContain('PROVISIONING_PROFILE_SPECIFIER = "Example Share Profile";')
        // Embedded in the device and the simulator app.
        ->and(substr_count($once, 'isa = PBXCopyFilesBuildPhase;'))->toBe(2)
        ->and(substr_count($once, '/* Embed Foundation Extensions */,'))->toBe(2)
        ->and(substr_count($once, '/* PBXTargetDependency */,'))->toBe(substr_count($original, '/* PBXTargetDependency */,') + 2)
        ->and(substr_count($once, '{'))->toBe(substr_count($once, '}'));
});

it('follows the app\'s bundle id when NativePHP rewrites it', function () {
    $original = nativephpResource('xcode/NativePHP.xcodeproj/project.pbxproj');
    $built = IosShareExtension::pbxproj($original, 'com.example.app.share', null);

    // NativePHP's setAppName sets every bundle id outside the test targets to the app's.
    $rewritten = (string) preg_replace('/(PRODUCT_BUNDLE_IDENTIFIER = )(?!com\.nativephp\.NativePHP(UI)?Tests)[^;]*;/', '$1com.example.app;', $built);

    expect(IosShareExtension::pbxproj($rewritten, 'com.example.app.share', null))->toContain('PRODUCT_BUNDLE_IDENTIFIER = com.example.app.share;');
});

it('adds the App Group to the app\'s entitlements once', function () {
    $empty = "<?xml version=\"1.0\"?>\n<plist version=\"1.0\">\n<dict>\n</dict>\n</plist>\n";
    $once = IosShareExtension::appEntitlements($empty, 'group.com.example.app');

    expect(IosShareExtension::appEntitlements($once, 'group.com.example.app'))->toBe($once)
        ->and(simplexml_load_string($once))->not->toBeFalse();

    $theirs = str_replace('<dict>', "<dict>\n\t<key>com.apple.security.application-groups</key>\n\t<array>\n\t\t<string>group.other</string>\n\t</array>", $empty);
    $merged = IosShareExtension::appEntitlements($theirs, 'group.com.example.app');

    expect($merged)->toContain('<string>group.other</string>')
        ->and($merged)->toContain('<string>group.com.example.app</string>')
        ->and(substr_count($merged, 'com.apple.security.application-groups'))->toBe(1);
});

it('offers the iOS extension only for accepted content', function () {
    $rule = IosShareExtension::activationRule(ShareTargets::fromConfig([
        'accept' => ['files' => ['application/pdf', 'image/*'], 'urls' => false, 'text' => true],
    ]));

    expect($rule)->toContain('"com.adobe.pdf"')
        ->and($rule)->toContain('"public.image"')
        ->and($rule)->toContain('"public.plain-text"')
        ->and($rule)->not->toContain('public.url');
});

it('rejects a config that would accept nothing or open outside the app', function (array $config) {
    ShareTargets::fromConfig($config);
})->with([
    'nothing' => [['accept' => ['files' => [], 'urls' => false, 'text' => false]]],
    'bad mime' => [['accept' => ['files' => ['pdf']]]],
    'external open' => [['accept' => ['urls' => true], 'open' => 'https://example.com']],
    'too many items' => [['accept' => ['urls' => true], 'max_items' => 0]],
])->throws(InvalidArgumentException::class);
