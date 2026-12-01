# Firstlight Share Receiver

Share Receiver puts your NativePHP Mobile app in the iOS and Android share sheet, so people can send it photos, files, links and text from other apps.

- **iOS:** a share extension, added to the Xcode project at build time, copies what was shared into an App Group folder the app reads.
- **Android:** an invisible activity copies the shared files into the app's own storage. It works whether or not the app is running.
- **One share, one batch:** everything shared in one go arrives as one `Share`, with its items in the order the share sheet gave them.
- **The app decides when files go:** a share stays on the phone until your app calls `ShareReceiver::delete()`, so an upload, a dismissed prompt or an app restart never loses or deletes files still in use.

Free and MIT licensed. Composer package `firstlightui/share-receiver`, PHP namespace `FirstlightUI\ShareReceiver`, Kotlin package `dev.firstlightui.plugins.share_receiver`. Requires PHP 8.4 or later, `nativephp/mobile` ^4.9, Android 8 (API 26) or later and iOS 18 or later.

## What this does not do

- **Upload anything.** What to do with a share is your app's business: upload it, attach it to a record, or show it. Delete it when you are done.
- **Show a compose screen on iOS.** The extension copies the share and closes. Your app shows whatever prompt it needs the next time it is in front.
- **Open the app on iOS without a URL scheme.** `open` needs `nativephp.deeplink_scheme` on iOS. Apple discourages share extensions opening their app, so leave `open` off unless you need it.

## Install

```bash
composer require firstlightui/share-receiver
php artisan native:plugin:register firstlightui/share-receiver
php artisan vendor:publish --tag=share-receiver-config
```

There is nothing to add to `Info.plist` or `AndroidManifest.xml` yourself: the plugin's build hook writes the share activity, the iOS extension target, its `Info.plist` and the App Group entitlements on every `native:run` and `native:build`.

### iOS signing

The extension is an app of its own inside yours, with the bundle ID `<app id>.share`, and both share the App Group `group.<app id>`. Simulators and development builds sign automatically; release builds need the setup below.

#### Release builds

Apple does not let an API key create an App Group or assign one to an identifier: the public App Store Connect API has no endpoint for it, and Xcode automatic signing with an API key stops with `Authentication failed: Make sure a bearer token was provided…`. Do steps 1 to 3 in the Apple Developer portal yourself.

1. **Open Certificates, IDs & Profiles.** Sign in at [developer.apple.com/account](https://developer.apple.com/account) and choose it under "Program resources", or go straight to [developer.apple.com/account/resources/identifiers/list](https://developer.apple.com/account/resources/identifiers/list). Check that the team switcher at the top right shows your app's team. Registering an App Group needs the Account Holder or Admin role. The portal is hard to use on a phone, so use a computer.
2. **Register the App Group.** Identifiers → **+** → **App Groups** → Continue. Enter a description and the identifier `group.<app id>`, then Continue → Register.
3. **Assign the group to both identifiers**, your app's `<app id>` and the extension's `<app id>.share`. Register `<app id>.share` first if it does not exist yet (Identifiers → **+** → **App IDs** → **App**). For each one: open it from the Identifiers list, tick **App Groups** → **Configure** → tick `group.<app id>` → Continue → **Save** → Confirm.

   Assigning the group to your app's identifier invalidates the app's existing provisioning profiles. Builds already uploaded to App Store Connect or in review are unaffected, but every new build fails to sign until you regenerate the app's profile (step 4) and upload it where you build, such as Bifrost.
4. **Create or regenerate the App Store profiles** for `<app id>` and `<app id>.share` (Profiles → **+** → **App Store Connect**). Do this after step 3, since a profile made earlier does not include the group. Both must use the same Apple Distribution certificate; on Bifrost, that is the certificate in the project's `.p12`. Note the extension profile's **name**. Profiles expire with their certificate, so renew both together.
5. **Name the extension's profile** in the build environment:

   ```dotenv
   SHARE_RECEIVER_IOS_PROVISIONING_PROFILE="<extension profile name>"
   ```

   The plugin puts this name on the extension target's Release configuration. For a local build, the profile must also be installed on the Mac, for example by double-clicking the downloaded `.mobileprovision`.

#### Bifrost

Bifrost installs only your app's profile, so the extension's profile reaches the build Mac through a custom build command. Xcode then finds it by the name in `SHARE_RECEIVER_IOS_PROVISIONING_PROFILE`.

1. **Upload the regenerated app profile** from step 4 to the Bifrost project's iOS credentials, with the distribution certificate's `.p12`.
2. **Read the extension profile's UUID** on a Mac:

   ```bash
   security cms -D -i extension.mobileprovision > extension.plist
   /usr/libexec/PlistBuddy -c "Print :Name" -c "Print :UUID" extension.plist
   ```

3. **Generate the custom build command.** It writes the profile to `~/Library/MobileDevice/Provisioning Profiles/<uuid>.mobileprovision` on the build Mac and does nothing on Android builds. Replace `<uuid>` with the UUID from step 2 and run this where `extension.mobileprovision` is:

   ```bash
   UUID=<uuid>
   B=$(base64 < extension.mobileprovision | tr -d '\n')
   printf 'if [ "$(uname -s)" = "Darwin" ]; then mkdir -p "$HOME/Library/MobileDevice/Provisioning Profiles" && printf %%s %s | base64 -D > "$HOME/Library/MobileDevice/Provisioning Profiles/%s.mobileprovision"; fi\n' "$B" "$UUID" > bifrost-command.txt
   ```

   A provisioning profile is not a secret, so it can sit inline in the command.
4. **Configure the Bifrost project.** Paste the contents of `bifrost-command.txt` as its custom build command, and add `SHARE_RECEIVER_IOS_PROVISIONING_PROFILE` with the extension profile's name to its environment variables.
5. **Check the first TestFlight build.** Install it, then share a photo to the app to confirm the extension is signed and the App Group works.

When the certificate is renewed, regenerate both profiles, upload the app's to Bifrost, and repeat steps 2 to 4 for the extension.

## Configure

```php
// config/share-receiver.php
'accept' => [
    'files' => ['image/*', 'application/pdf'], // MIME types; ['*/*'] for any file
    'urls' => true,                            // web links, such as from Safari
    'text' => false,                           // plain text, such as from Notes
],
'max_items' => 20,
'open' => '/inbox',                            // or null to stay in the sending app
```

These are compiled into the app, so a change takes effect on the next build.

## Receive shares

A share lands in the inbox complete, or not at all. `ShareReceived` tells the live screen and Laravel's listeners about each new share, once per launch: straight away when the app is running, and otherwise when the first screen mounts or the app comes back to the front.

```php
use FirstlightUI\ShareReceiver\Events\ShareReceived;
use FirstlightUI\ShareReceiver\Facades\ShareReceiver;
use Native\Mobile\Attributes\On;

public function mount(): void
{
    // A share may have arrived while another screen was showing.
    $this->shares = ShareReceiver::pending();
}

#[On(ShareReceived::class)]
public function received(string $shareId, int $itemCount): void
{
    $this->shares = ShareReceiver::pending();
}
```

Each `Share` has an `id`, `receivedAt`, and `items` in share order. Each `SharedItem` is one of:

| `kind` | Fields |
|---|---|
| `SharedItemKind::File` | `path` (in the inbox), `name` (the original name), `mimeType`, `size`. Photos and videos are files; `isImage()` tells them apart. |
| `SharedItemKind::Url` | `url`, and `title` when the sending app gave one. |
| `SharedItemKind::Text` | `text`. |

`$share->files()`, `urls()` and `texts()` filter the items, keeping their order. `skipped` counts items the share sheet sent that the app doesn't accept or couldn't read.

## Claim, then delete

```php
$share = ShareReceiver::claim($shareId);   // out of pending(); files stay

UploadDocuments::dispatch($share->id, array_map(fn ($f) => $f->path, $share->files()));

// In the job, once the upload succeeded:
ShareReceiver::delete($shareId);           // removes the share and its files

// Or, when it failed for good, offer it again:
ShareReceiver::release($shareId);
```

`claim()` only takes a share out of `pending()`, so a second screen or the next launch doesn't offer it twice. Hiding a prompt, leaving the screen or quitting the app never deletes files. Only `delete()` does. `ShareReceiver::all()` lists claimed shares too, such as ones an interrupted upload left behind.

## Privacy

Shared files stay in the app's private storage, or the App Group container on iOS, until your app deletes them. Delete shares the person dismisses.

## Development

```bash
composer test && composer lint && composer analyse
resources/android/gradlew -p resources/android compileHostCheckKotlin   # needs ANDROID_HOME with platform 36
bin/typecheck-ios                                                       # needs Xcode
```
