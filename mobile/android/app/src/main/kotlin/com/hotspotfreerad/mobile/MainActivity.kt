package com.hotspotfreerad.mobile

import android.Manifest
import android.annotation.SuppressLint
import android.bluetooth.BluetoothAdapter
import android.bluetooth.BluetoothManager
import android.bluetooth.BluetoothSocket
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.os.Handler
import android.os.Looper
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import io.flutter.embedding.android.FlutterFragmentActivity
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel
import java.util.UUID
import kotlin.concurrent.thread

// FlutterFragmentActivity, not plain FlutterActivity -- local_auth's Android
// side needs a FragmentActivity to host the native BiometricPrompt dialog
// for the customer app's app-lock feature. A drop-in superset with no
// behavior change for the operator flavor; both flavors share this one
// Activity class.
//
// 2026-12-18 (Phase 5): also hosts a small classic-Bluetooth bridge for
// thermal printers. Most cheap 58/80mm receipt printers speak classic
// Bluetooth serial (SPP), which the previous BLE-only library couldn't
// reach. This lists the phone's already-paired devices and writes raw
// ESC/POS bytes over an RFCOMM socket -- no third-party plugin (and no
// commercial licence) needed.
class MainActivity : FlutterFragmentActivity() {
    private val channelName = "hotspotfreerad/classic_bluetooth"
    private val sppUuid: UUID = UUID.fromString("00001101-0000-1000-8000-00805F9B34FB")
    private val permissionRequestCode = 7319
    private var pendingPermissionResult: MethodChannel.Result? = null

    override fun configureFlutterEngine(flutterEngine: FlutterEngine) {
        super.configureFlutterEngine(flutterEngine)

        MethodChannel(flutterEngine.dartExecutor.binaryMessenger, channelName).setMethodCallHandler { call, result ->
            when (call.method) {
                "requestPermission" -> requestConnectPermission(result)
                "bondedDevices" -> bondedDevices(result)
                "print" -> {
                    val address = call.argument<String>("address")
                    val bytes = call.argument<ByteArray>("bytes")
                    if (address == null || bytes == null) {
                        result.error("bad_args", "address and bytes are required", null)
                    } else {
                        print(address, bytes, result)
                    }
                }
                else -> result.notImplemented()
            }
        }
    }

    private fun hasConnectPermission(): Boolean =
        Build.VERSION.SDK_INT < Build.VERSION_CODES.S ||
            ContextCompat.checkSelfPermission(this, Manifest.permission.BLUETOOTH_CONNECT) == PackageManager.PERMISSION_GRANTED

    private fun requestConnectPermission(result: MethodChannel.Result) {
        if (hasConnectPermission()) {
            result.success(true)
            return
        }
        pendingPermissionResult = result
        ActivityCompat.requestPermissions(this, arrayOf(Manifest.permission.BLUETOOTH_CONNECT), permissionRequestCode)
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (requestCode == permissionRequestCode) {
            pendingPermissionResult?.success(grantResults.isNotEmpty() && grantResults[0] == PackageManager.PERMISSION_GRANTED)
            pendingPermissionResult = null
        }
    }

    private fun adapter(): BluetoothAdapter? =
        (getSystemService(Context.BLUETOOTH_SERVICE) as? BluetoothManager)?.adapter

    @SuppressLint("MissingPermission")
    private fun bondedDevices(result: MethodChannel.Result) {
        if (!hasConnectPermission()) {
            result.error("no_permission", "Bluetooth permission not granted", null)
            return
        }
        val adapter = adapter()
        if (adapter == null || !adapter.isEnabled) {
            result.error("bluetooth_off", "Bluetooth is off or unavailable", null)
            return
        }
        result.success(adapter.bondedDevices.map { mapOf("name" to (it.name ?: it.address), "address" to it.address) })
    }

    @SuppressLint("MissingPermission")
    private fun print(address: String, bytes: ByteArray, result: MethodChannel.Result) {
        val main = Handler(Looper.getMainLooper())
        if (!hasConnectPermission()) {
            result.error("no_permission", "Bluetooth permission not granted", null)
            return
        }
        val adapter = adapter()
        if (adapter == null || !adapter.isEnabled) {
            result.error("bluetooth_off", "Bluetooth is off or unavailable", null)
            return
        }

        thread {
            var socket: BluetoothSocket? = null
            try {
                val device = adapter.getRemoteDevice(address)
                adapter.cancelDiscovery()
                socket = try {
                    device.createRfcommSocketToServiceRecord(sppUuid).also { it.connect() }
                } catch (first: Exception) {
                    // Some printers only accept the channel-1 fallback socket.
                    socket?.close()
                    val method = device.javaClass.getMethod("createRfcommSocket", Int::class.javaPrimitiveType)
                    (method.invoke(device, 1) as BluetoothSocket).also { it.connect() }
                }

                val out = socket!!.outputStream
                // Small chunks with a pause keep cheap printers' buffers
                // from overflowing on a long batch.
                var offset = 0
                while (offset < bytes.size) {
                    val end = minOf(offset + 512, bytes.size)
                    out.write(bytes, offset, end - offset)
                    out.flush()
                    offset = end
                    Thread.sleep(20)
                }
                Thread.sleep(300)
                main.post { result.success(true) }
            } catch (e: Exception) {
                main.post { result.error("print_failed", e.message ?: "Could not print", null) }
            } finally {
                try {
                    socket?.close()
                } catch (_: Exception) {
                }
            }
        }
    }
}
