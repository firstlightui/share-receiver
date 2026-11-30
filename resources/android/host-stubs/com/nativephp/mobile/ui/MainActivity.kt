// Stand-in for NativePHP's MainActivity, used only by the hostCheck compile.
// Signatures copied from nativephp/mobile 4.9 resources/androidstudio/.../ui/MainActivity.kt.
package com.nativephp.mobile.ui

import androidx.fragment.app.FragmentActivity

class MainActivity : FragmentActivity() {
    companion object {
        var instance: MainActivity? = null
            private set
    }
}
