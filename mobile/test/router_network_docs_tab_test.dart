import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/features/remote_access/router_network_docs_tab.dart';
import 'package:mobile/models/mikrotik_router.dart';
import 'package:mobile/models/router_network_doc.dart';

void main() {
  final doc = RouterNetworkDoc.fromJson({
    'router': {
      'name': 'Doc Router',
      'shop': 'Doc Shop',
      'bridge': 'bridge-lan',
    },
    'networks': [
      {
        'key': 'hotspot',
        'name': 'Customer hotspot',
        'color': 'green',
        'vlan_id': 20,
        'interface': 'vlan-hotspot',
        'gateway': '10.5.50.1/23',
        'pool': '10.5.50.10-10.5.51.250',
        'addressing': 'DHCP',
        'access': 'Captive portal sign-in',
        'access_ports': ['ether4'],
        'tagged_ports': ['ether2'],
        'wifi_interfaces': ['wifi1'],
      },
    ],
    'ports': [
      {
        'interface': 'ether1',
        'mode': 'wan',
        'label': 'WAN 1',
        'color': 'orange',
        'tagged_vlans': [],
        'description': 'Internet uplink',
      },
      {
        'interface': 'ether2',
        'mode': 'trunk',
        'label': 'Trunk',
        'color': 'indigo',
        'tagged_vlans': [10, 20],
        'description': 'All VLANs',
      },
      {
        'interface': 'ether4',
        'mode': 'access',
        'label': 'Customer hotspot',
        'color': 'green',
        'pvid': 20,
        'tagged_vlans': [],
        'description': 'Untagged',
      },
    ],
    'wifi': [
      {
        'ssid': 'Shop Wi-Fi',
        'interface': 'wifi1',
        'network': 'Customer hotspot',
        'vlan_id': 20,
        'security': 'Open (captive portal)',
      },
    ],
  });

  testWidgets('renders the faceplate, networks, ports and Wi-Fi', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(1080, 4000);
    tester.view.devicePixelRatio = 2.5;
    addTearDown(tester.view.reset);

    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          routerNetworkDocProvider.overrideWith((ref, id) async => doc),
        ],
        child: MaterialApp(
          home: Scaffold(
            body: RouterNetworkDocsTab(
              router: MikrotikRouter.fromJson({'id': 1, 'name': 'Doc Router'}),
            ),
          ),
        ),
      ),
    );
    await tester.pump();
    await tester.pump();

    expect(find.text('Live check'), findsOneWidget);
    expect(find.text('Share PDF'), findsOneWidget);
    expect(find.text('Networks (VLANs)'), findsOneWidget);
    expect(find.text('VLAN 20'), findsWidgets);
    expect(find.text('Trunk, tagged 10, 20'), findsOneWidget);
    expect(find.text('Access, untagged VLAN 20'), findsOneWidget);
    expect(find.text('Shop Wi-Fi'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
