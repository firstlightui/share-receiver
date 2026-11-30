<?php

declare(strict_types=1);

namespace FirstlightUI\ShareReceiver\Build;

use RuntimeException;

/**
 * Adds the share extension target to NativePHP's Xcode project and writes its Info.plist and
 * entitlements.
 *
 * NativePHP has no way for a plugin to declare an app extension, so the target goes into
 * project.pbxproj directly. Every object this adds has an id starting with OBJECT_PREFIX, so each
 * build first removes them all and adds them again: the project persists between builds, and
 * NativePHP rewrites bundle ids and versions in it before plugins compile.
 */
final class IosShareExtension
{
    public const string TARGET = 'ShareReceiverExtension';

    /** The extension's Swift sources, beside the app's NativePHP folder. */
    public const string SOURCE_DIR = 'ShareReceiverExtension';

    public const string INFO_PLIST = 'ShareReceiverExtension-Info.plist';

    public const string ENTITLEMENTS = 'ShareReceiverExtension.entitlements';

    /** Darwin notification the extension posts after writing a share. Matches the Swift sides. */
    public const string ARRIVED_NOTIFICATION = 'dev.firstlightui.share-receiver.arrived';

    private const string OBJECT_PREFIX = 'F15A5E';

    private const array APP_TARGETS = ['NativePHP', 'NativePHP-simulator'];

    /** MIME types the activation rule can name, as Uniform Type Identifiers. */
    private const array UTIS = [
        '*/*' => 'public.data',
        'image/*' => 'public.image',
        'video/*' => 'public.movie',
        'audio/*' => 'public.audio',
        'text/*' => 'public.text',
        'application/pdf' => 'com.adobe.pdf',
        'image/jpeg' => 'public.jpeg',
        'image/png' => 'public.png',
        'image/heic' => 'public.heic',
        'image/gif' => 'com.compuserve.gif',
        'text/plain' => 'public.plain-text',
        'text/csv' => 'public.comma-separated-values-text',
        'application/json' => 'public.json',
        'application/zip' => 'public.zip-archive',
        'application/msword' => 'com.microsoft.word.doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'org.openxmlformats.wordprocessingml.document',
        'application/vnd.ms-excel' => 'com.microsoft.excel.xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'org.openxmlformats.spreadsheetml.sheet',
    ];

    public static function bundleId(string $appId, string $suffix): string
    {
        return $appId.'.'.$suffix;
    }

    public static function appGroup(string $appId, ?string $configured): string
    {
        return $configured !== null && $configured !== '' ? $configured : 'group.'.$appId;
    }

    /**
     * The Uniform Type Identifiers that offer the extension in the share sheet. A specific MIME
     * type with no entry offers it for any file; the extension then keeps only matching files.
     *
     * @return list<string>
     */
    public static function activationTypes(ShareTargets $targets): array
    {
        $types = [];

        foreach ($targets->fileTypes as $mime) {
            $types[] = self::UTIS[$mime] ?? 'public.data';
        }

        if ($targets->urls) {
            $types[] = 'public.url';
        }

        if ($targets->text) {
            $types[] = 'public.plain-text';
        }

        return array_values(array_unique($types));
    }

    public static function activationRule(ShareTargets $targets): string
    {
        $conditions = implode(' || ', array_map(
            fn (string $uti) => 'ANY $attachment.registeredTypeIdentifiers UTI-CONFORMS-TO "'.$uti.'"',
            self::activationTypes($targets),
        ));

        return 'SUBQUERY(extensionItems, $extensionItem, SUBQUERY($extensionItem.attachments, $attachment, '
            .$conditions.').@count >= 1).@count >= 1';
    }

    /**
     * @return array<string, mixed>
     */
    public static function infoPlist(ShareTargets $targets, string $appGroup, string $displayName, ?string $openUrl): array
    {
        return [
            'CFBundleDevelopmentRegion' => '$(DEVELOPMENT_LANGUAGE)',
            'CFBundleDisplayName' => $displayName,
            'CFBundleExecutable' => '$(EXECUTABLE_NAME)',
            'CFBundleIdentifier' => '$(PRODUCT_BUNDLE_IDENTIFIER)',
            'CFBundleInfoDictionaryVersion' => '6.0',
            'CFBundleName' => '$(PRODUCT_NAME)',
            'CFBundlePackageType' => '$(PRODUCT_BUNDLE_PACKAGE_TYPE)',
            'CFBundleShortVersionString' => '$(MARKETING_VERSION)',
            'CFBundleVersion' => '$(CURRENT_PROJECT_VERSION)',
            'FirstlightShareReceiverAppGroup' => $appGroup,
            'FirstlightShareReceiverFiles' => $targets->fileTypes,
            'FirstlightShareReceiverUrls' => $targets->urls,
            'FirstlightShareReceiverText' => $targets->text,
            'FirstlightShareReceiverMaxItems' => $targets->maxItems,
            'FirstlightShareReceiverOpenURL' => $openUrl ?? '',
            'NSExtension' => [
                'NSExtensionAttributes' => [
                    'NSExtensionActivationRule' => self::activationRule($targets),
                ],
                'NSExtensionPointIdentifier' => 'com.apple.share-services',
                'NSExtensionPrincipalClass' => '$(PRODUCT_MODULE_NAME).ShareViewController',
            ],
        ];
    }

    public static function entitlements(string $appGroup): string
    {
        return <<<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
	<key>com.apple.security.application-groups</key>
	<array>
		<string>{$appGroup}</string>
	</array>
</dict>
</plist>

PLIST;
    }

    /**
     * Add the App Group to the app's own entitlements, replacing any groups this plugin added before.
     */
    public static function appEntitlements(string $plist, string $appGroup): string
    {
        $key = '<key>com.apple.security.application-groups</key>';

        if (! str_contains($plist, $key)) {
            $entry = "\t{$key}\n\t<array>\n\t\t<string>{$appGroup}</string>\n\t</array>\n";
            $patched = preg_replace('/(<\/dict>\s*<\/plist>\s*)$/s', $entry.'$1', $plist, 1, $count);

            if ($count !== 1) {
                throw new RuntimeException('share-receiver could not find the end of NativePHP.entitlements.');
            }

            return (string) $patched;
        }

        // Another plugin or the app declares groups already: add ours to the list.
        return (string) preg_replace_callback(
            '/('.preg_quote($key, '/').'\s*<array>)(.*?)(\s*<\/array>)/s',
            function (array $m) use ($appGroup): string {
                if (str_contains($m[2], '<string>'.$appGroup.'</string>')) {
                    return $m[0];
                }

                return $m[1].$m[2]."\n\t\t<string>{$appGroup}</string>".$m[3];
            },
            $plist,
            1,
        );
    }

    /**
     * The project with this plugin's extension target, embedded in the device and simulator apps.
     */
    public static function pbxproj(string $pbxproj, string $bundleId, ?string $provisioningProfile): string
    {
        $pbxproj = self::strip($pbxproj);

        $team = self::setting($pbxproj, 'DEVELOPMENT_TEAM') ?? '""';
        $marketing = self::setting($pbxproj, 'MARKETING_VERSION') ?? '1.0';
        $build = self::setting($pbxproj, 'CURRENT_PROJECT_VERSION') ?? '1';

        $id = fn (int $n): string => self::OBJECT_PREFIX.sprintf('%018X', $n);

        $product = $id(1);
        $group = $id(2);
        $target = $id(3);
        $sources = $id(4);
        $frameworks = $id(5);
        $resources = $id(6);
        $configList = $id(7);
        $debug = $id(8);
        $release = $id(9);

        $objects = self::object($product, self::TARGET.'.appex', [
            'isa = PBXFileReference;',
            'explicitFileType = "wrapper.app-extension";',
            'includeInIndex = 0;',
            'path = '.self::TARGET.'.appex;',
            'sourceTree = BUILT_PRODUCTS_DIR;',
        ]).self::object($group, self::SOURCE_DIR, [
            'isa = PBXFileSystemSynchronizedRootGroup;',
            'path = '.self::SOURCE_DIR.';',
            'sourceTree = "<group>";',
        ]);

        foreach ([[$sources, 'Sources', 'PBXSourcesBuildPhase'], [$frameworks, 'Frameworks', 'PBXFrameworksBuildPhase'], [$resources, 'Resources', 'PBXResourcesBuildPhase']] as [$phaseId, $name, $isa]) {
            $objects .= self::object($phaseId, $name, [
                "isa = {$isa};",
                'buildActionMask = 2147483647;',
                "files = (\n\t\t\t);",
                'runOnlyForDeploymentPostprocessing = 0;',
            ]);
        }

        $objects .= self::object($target, self::TARGET, [
            'isa = PBXNativeTarget;',
            "buildConfigurationList = {$configList} /* Build configuration list for PBXNativeTarget \"".self::TARGET.'" */;',
            "buildPhases = (\n\t\t\t\t{$sources} /* Sources */,\n\t\t\t\t{$frameworks} /* Frameworks */,\n\t\t\t\t{$resources} /* Resources */,\n\t\t\t);",
            "buildRules = (\n\t\t\t);",
            "dependencies = (\n\t\t\t);",
            "fileSystemSynchronizedGroups = (\n\t\t\t\t{$group} /* ".self::SOURCE_DIR." */,\n\t\t\t);",
            'name = '.self::TARGET.';',
            'productName = '.self::TARGET.';',
            "productReference = {$product} /* ".self::TARGET.'.appex */;',
            'productType = "com.apple.product-type.app-extension";',
        ]).self::object($configList, 'Build configuration list for PBXNativeTarget "'.self::TARGET.'"', [
            'isa = XCConfigurationList;',
            "buildConfigurations = (\n\t\t\t\t{$debug} /* Debug */,\n\t\t\t\t{$release} /* Release */,\n\t\t\t);",
            'defaultConfigurationIsVisible = 0;',
            'defaultConfigurationName = Release;',
        ]);

        foreach ([[$debug, 'Debug'], [$release, 'Release']] as [$configId, $name]) {
            $settings = [
                'APPLICATION_EXTENSION_API_ONLY = YES;',
                'CODE_SIGN_ENTITLEMENTS = '.self::ENTITLEMENTS.';',
                'CODE_SIGN_STYLE = Automatic;',
                "CURRENT_PROJECT_VERSION = {$build};",
                "DEVELOPMENT_TEAM = {$team};",
                'GENERATE_INFOPLIST_FILE = NO;',
                'INFOPLIST_FILE = "'.self::INFO_PLIST.'";',
                'IPHONEOS_DEPLOYMENT_TARGET = 18.0;',
                "LD_RUNPATH_SEARCH_PATHS = (\n\t\t\t\t\t\"\$(inherited)\",\n\t\t\t\t\t\"@executable_path/Frameworks\",\n\t\t\t\t\t\"@executable_path/../../Frameworks\",\n\t\t\t\t);",
                "MARKETING_VERSION = {$marketing};",
                "PRODUCT_BUNDLE_IDENTIFIER = {$bundleId};",
                'PRODUCT_NAME = "$(TARGET_NAME)";',
                'SKIP_INSTALL = YES;',
                'SWIFT_VERSION = 5.0;',
                'TARGETED_DEVICE_FAMILY = "1,2";',
            ];

            if ($provisioningProfile !== null && $provisioningProfile !== '' && $name === 'Release') {
                $settings[] = 'PROVISIONING_PROFILE_SPECIFIER = "'.addcslashes($provisioningProfile, '"\\').'";';
            }

            $objects .= self::object($configId, $name, [
                'isa = XCBuildConfiguration;',
                "buildSettings = {\n\t\t\t\t".implode("\n\t\t\t\t", $settings)."\n\t\t\t};",
                "name = {$name};",
            ]);
        }

        $n = 10;

        foreach (self::APP_TARGETS as $appTarget) {
            $appTargetId = self::targetId($pbxproj, $appTarget);
            $proxy = $id($n++);
            $dependency = $id($n++);
            $buildFile = $id($n++);
            $embed = $id($n++);

            $objects .= self::object($proxy, 'PBXContainerItemProxy', [
                'isa = PBXContainerItemProxy;',
                'containerPortal = '.self::projectId($pbxproj).' /* Project object */;',
                'proxyType = 1;',
                "remoteGlobalIDString = {$target};",
                'remoteInfo = '.self::TARGET.';',
            ]).self::object($dependency, 'PBXTargetDependency', [
                'isa = PBXTargetDependency;',
                "target = {$target} /* ".self::TARGET.' */;',
                "targetProxy = {$proxy} /* PBXContainerItemProxy */;",
            ]).self::object($buildFile, self::TARGET.'.appex in Embed Foundation Extensions', [
                'isa = PBXBuildFile;',
                "fileRef = {$product} /* ".self::TARGET.'.appex */;',
                'settings = {ATTRIBUTES = (RemoveHeadersOnCopy, ); };',
            ]).self::object($embed, 'Embed Foundation Extensions', [
                'isa = PBXCopyFilesBuildPhase;',
                'buildActionMask = 2147483647;',
                'dstPath = "";',
                'dstSubfolderSpec = 13;',
                "files = (\n\t\t\t\t{$buildFile} /* ".self::TARGET.".appex in Embed Foundation Extensions */,\n\t\t\t);",
                'name = "Embed Foundation Extensions";',
                'runOnlyForDeploymentPostprocessing = 0;',
            ]);

            $pbxproj = self::inTarget($pbxproj, $appTargetId, 'buildPhases', "{$embed} /* Embed Foundation Extensions */");
            $pbxproj = self::inTarget($pbxproj, $appTargetId, 'dependencies', "{$dependency} /* PBXTargetDependency */");
        }

        $pbxproj = self::replaceOnce($pbxproj, '/(\n\tobjects = \{\n)/', '$1'.self::escape($objects), 'the objects list');
        $pbxproj = self::replaceOnce($pbxproj, '/(\n\t\t\ttargets = \(\n)/', '$1'."\t\t\t\t{$target} /* ".self::TARGET." */,\n", 'the project targets');
        $pbxproj = self::intoGroup($pbxproj, self::match($pbxproj, '/productRefGroup = ([0-9A-F]{24})/', 'the products group'), "{$product} /* ".self::TARGET.'.appex */');

        return self::intoGroup($pbxproj, self::match($pbxproj, '/mainGroup = ([0-9A-F]{24})/', 'the main group'), "{$group} /* ".self::SOURCE_DIR.' */');
    }

    /**
     * The project without anything this plugin added.
     */
    public static function strip(string $pbxproj): string
    {
        $prefix = self::OBJECT_PREFIX;
        $pbxproj = (string) preg_replace("/^\\t\\t{$prefix}[0-9A-F]{18} \\/\\*[^\\n]*\\*\\/ = \\{\\n.*?\\n\\t\\t\\};\\n/ms", '', $pbxproj);

        return (string) preg_replace("/^\\t+{$prefix}[0-9A-F]{18} \\/\\*[^\\n]*\\*\\/,\\n/m", '', $pbxproj);
    }

    /**
     * @param  list<string>  $lines
     */
    private static function object(string $id, string $comment, array $lines): string
    {
        return "\t\t{$id} /* {$comment} */ = {\n\t\t\t".implode("\n\t\t\t", $lines)."\n\t\t};\n";
    }

    private static function setting(string $pbxproj, string $key): ?string
    {
        return preg_match('/\n\t+'.$key.' = ([^;\n]+);/', $pbxproj, $m) === 1 ? $m[1] : null;
    }

    private static function projectId(string $pbxproj): string
    {
        return self::match($pbxproj, '/\n\t\t([0-9A-F]{24}) \/\* Project object \*\/ = \{/', 'the project object');
    }

    private static function targetId(string $pbxproj, string $name): string
    {
        $quoted = preg_quote(str_contains($name, '-') ? '"'.$name.'"' : $name, '/');

        return self::match($pbxproj, '/\n\t\t([0-9A-F]{24}) \/\* '.preg_quote($name, '/').' \*\/ = \{\n\t\t\tisa = PBXNativeTarget;.*?\n\t\t\tname = '.$quoted.';/s', "the {$name} target");
    }

    private static function inTarget(string $pbxproj, string $targetId, string $list, string $entry): string
    {
        $pattern = '/(\n\t\t'.$targetId.' \/\*[^\n]*\*\/ = \{\n\t\t\tisa = PBXNativeTarget;.*?\n\t\t\t'.$list.' = \(\n.*?)(\t\t\t\);)/s';

        return self::replaceOnce($pbxproj, $pattern, '$1'.self::escape("\t\t\t\t{$entry},\n").'$2', "the {$list} of target {$targetId}");
    }

    private static function intoGroup(string $pbxproj, string $groupId, string $entry): string
    {
        $pattern = '/(\n\t\t'.$groupId.'(?: \/\*[^\n]*\*\/)? = \{\n\t\t\tisa = PBXGroup;\n\t\t\tchildren = \(\n)/';

        return self::replaceOnce($pbxproj, $pattern, '$1'.self::escape("\t\t\t\t{$entry},\n"), "group {$groupId}");
    }

    private static function match(string $subject, string $pattern, string $what): string
    {
        if (preg_match($pattern, $subject, $m) !== 1) {
            throw new RuntimeException("share-receiver could not find {$what} in project.pbxproj.");
        }

        return $m[1];
    }

    private static function replaceOnce(string $subject, string $pattern, string $replacement, string $what): string
    {
        $result = preg_replace($pattern, $replacement, $subject, 1, $count);

        if ($count !== 1 || ! is_string($result)) {
            throw new RuntimeException("share-receiver could not find {$what} in project.pbxproj.");
        }

        return $result;
    }

    private static function escape(string $replacement): string
    {
        return str_replace(['\\', '$'], ['\\\\', '\\$'], $replacement);
    }
}
