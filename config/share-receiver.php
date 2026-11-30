<?php

return [

    /*
    |--------------------------------------------------------------------------
    | What people can share to the app
    |--------------------------------------------------------------------------
    |
    | The share sheet offers the app only for content listed here. `files`
    | lists MIME types, with wildcards such as `image/*`; photos and
    | videos are files. `urls` accepts web links and `text` plain text. These
    | are compiled into the app, so a change takes effect on the next build.
    |
    */

    'accept' => [
        'files' => ['*/*'],   // every file
        'urls' => true,
        'text' => true,
    ],

    /*
    | The most items one share may carry. Items past it are dropped.
    */

    'max_items' => 20,

    /*
    |--------------------------------------------------------------------------
    | Opening the app
    |--------------------------------------------------------------------------
    |
    | The path of the screen to open after a share, such as '/inbox'. Null
    | keeps the person in the app they shared from: the share waits in the
    | inbox, and ShareReceived fires the next time the app comes forward. On
    | iOS opening a path needs nativephp.deeplink_scheme.
    |
    */

    'open' => null,

    /*
    |--------------------------------------------------------------------------
    | iOS
    |--------------------------------------------------------------------------
    |
    | iOS receives shares in a share extension, an app of its own inside yours,
    | with the bundle ID `<app id>.<extension suffix>`. The extension and the
    | app pass shares through an App Group, `group.<app id>` unless set here.
    | `provisioning_profile` names the extension's App Store profile for
    | signed release builds; see the README's "Release builds" section.
    |
    */

    'ios' => [
        'extension_suffix' => 'share',
        'app_group' => env('SHARE_RECEIVER_IOS_APP_GROUP'),
        'provisioning_profile' => env('SHARE_RECEIVER_IOS_PROVISIONING_PROFILE'),
    ],

];
