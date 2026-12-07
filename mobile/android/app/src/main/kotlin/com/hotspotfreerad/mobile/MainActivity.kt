package com.hotspotfreerad.mobile

import io.flutter.embedding.android.FlutterFragmentActivity

// FlutterFragmentActivity, not plain FlutterActivity -- local_auth's Android
// side needs a FragmentActivity to host the native BiometricPrompt dialog
// for the customer app's app-lock feature. A drop-in superset with no
// behavior change for the operator flavor, which doesn't use local_auth at
// all; both flavors share this one Activity class.
class MainActivity : FlutterFragmentActivity()
