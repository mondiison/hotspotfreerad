<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ __('Network documentation - :router', ['router' => $doc['router']['name']]) }}</title>
    <style>
        @page { margin: 16mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9pt; color: #18181b; }
        h1 { font-size: 16pt; margin: 0 0 2mm; }
        h2 { font-size: 11pt; margin: 6mm 0 2mm; padding-bottom: 1mm; border-bottom: 1px solid #d4d4d8; }
        .muted { color: #71717a; }
        .mono { font-family: DejaVu Sans Mono, monospace; font-size: 8pt; }
        table { width: 100%; border-collapse: collapse; }
        th { text-align: left; font-size: 7.5pt; color: #52525b; border-bottom: 1px solid #a1a1aa; padding: 1.5mm 2mm 1.5mm 0; }
        td { vertical-align: top; border-bottom: 1px solid #e4e4e7; padding: 1.5mm 2mm 1.5mm 0; }
        .meta td { border: none; padding: 0.8mm 4mm 0.8mm 0; }
        .face { width: auto; border-collapse: separate; border-spacing: 1.5mm; background: #27272a; border-radius: 2mm; }
        .face td { border: none; width: 15mm; height: 13mm; text-align: center; vertical-align: middle; color: #fff; font-size: 7pt; border-radius: 1mm; padding: 0.5mm; }
        .tag { display: inline-block; padding: 0.3mm 1.5mm; border-radius: 1mm; color: #fff; font-size: 7.5pt; }
        .ok { color: #15803d; } .bad { color: #b91c1c; } .warn { color: #b45309; }
        .c-orange { background: #ea580c; } .c-indigo { background: #4f46e5; } .c-purple { background: #9333ea; }
        .c-green { background: #16a34a; } .c-blue { background: #2563eb; } .c-pink { background: #db2777; }
        .c-cyan { background: #0891b2; } .c-lime { background: #65a30d; } .c-zinc { background: #71717a; }
    </style>
</head>
<body>
    <h1>{{ $doc['router']['name'] }}</h1>
    <div class="muted">{{ __('Network documentation, generated :date from saved settings.', ['date' => \Illuminate\Support\Carbon::parse($doc['router']['generated_at'])->displayTz()->format('d M Y H:i')]) }}</div>

    <table class="meta" style="margin-top: 4mm;">
        <tr>
            <td><span class="muted">{{ __('Shop') }}</span><br>{{ $doc['router']['shop'] ?? '-' }}</td>
            <td><span class="muted">{{ __('Model') }}</span><br>{{ $doc['router']['model'] ?? 'Not detected yet' }}</td>
            <td><span class="muted">{{ __('NAS identifier') }}</span><br><span class="mono">{{ $doc['router']['nas_identifier'] }}</span></td>
            <td><span class="muted">{{ __('Tunnel') }}</span><br><span class="mono">{{ collect([$doc['router']['wireguard_ip'] ? 'WG '.$doc['router']['wireguard_ip'] : null, $doc['router']['zerotier_ip'] ? 'ZT '.$doc['router']['zerotier_ip'] : null])->filter()->implode(' / ') ?: '-' }}</span></td>
            <td><span class="muted">{{ __('Bridge') }}</span><br><span class="mono">{{ $doc['router']['bridge'] }}</span></td>
        </tr>
    </table>

    <h2>{{ __('Port layout') }}</h2>
    <table class="face">
        <tr>
            @foreach ($doc['ports'] as $port)
                <td class="c-{{ $port['color'] }}">
                    <strong>{{ $port['interface'] }}</strong><br>
                    {{ $port['label'] }}<br>
                    @if ($port['mode'] === 'access') VLAN {{ $port['pvid'] }} @elseif ($port['mode'] === 'trunk') Tagged @elseif ($port['mode'] === 'wan') Uplink @else Off @endif
                </td>
                @if ($loop->iteration % 10 === 0 && ! $loop->last)
                    </tr><tr>
                @endif
            @endforeach
        </tr>
    </table>

    <h2>{{ __('Networks (VLANs)') }}</h2>
    <table>
        <tr><th>{{ __('Network') }}</th><th>{{ __('VLAN') }}</th><th>{{ __('Gateway') }}</th><th>{{ __('Addresses') }}</th><th>{{ __('Access ports') }}</th><th>{{ __('Tagged on') }}</th><th>{{ __('Wi-Fi') }}</th><th>{{ __('Who can join') }}</th></tr>
        @foreach ($doc['networks'] as $network)
            <tr>
                <td><span class="tag c-{{ $network['color'] }}">{{ $network['name'] }}</span></td>
                <td class="mono">{{ $network['vlan_id'] }}<br><span class="muted">{{ $network['interface'] }}</span></td>
                <td class="mono">{{ $network['gateway'] }}</td>
                <td class="mono">{{ $network['pool'] }}<br><span class="muted">{{ $network['addressing'] }}</span></td>
                <td class="mono">{{ implode(', ', $network['access_ports']) ?: '-' }}</td>
                <td class="mono">{{ implode(', ', $network['tagged_ports']) ?: '-' }}</td>
                <td class="mono">{{ implode(', ', $network['wifi_interfaces']) ?: '-' }}</td>
                <td>{{ $network['access'] }}</td>
            </tr>
        @endforeach
    </table>

    <h2>{{ __('Ports') }}</h2>
    <table>
        <tr><th>{{ __('Port') }}</th><th>{{ __('Role') }}</th><th>{{ __('Mode') }}</th><th>{{ __('Untagged (PVID)') }}</th><th>{{ __('Tagged VLANs') }}</th><th>{{ __('Notes') }}</th></tr>
        @foreach ($doc['ports'] as $port)
            <tr>
                <td class="mono">{{ $port['interface'] }}</td>
                <td><span class="tag c-{{ $port['color'] }}">{{ $port['label'] }}</span></td>
                <td>{{ ['wan' => 'WAN', 'trunk' => 'Trunk', 'access' => 'Access', 'disabled' => 'Disabled'][$port['mode']] ?? $port['mode'] }}</td>
                <td class="mono">{{ $port['pvid'] ?? '-' }}</td>
                <td class="mono">{{ implode(', ', $port['tagged_vlans']) ?: '-' }}</td>
                <td>{{ $port['description'] }}</td>
            </tr>
        @endforeach
    </table>

    @if ($doc['wifi'] !== [])
        <h2>{{ __('Wi-Fi networks') }}</h2>
        <table>
            <tr><th>{{ __('Name (SSID)') }}</th><th>{{ __('Interface') }}</th><th>{{ __('Radio') }}</th><th>{{ __('Network') }}</th><th>{{ __('VLAN') }}</th><th>{{ __('Security') }}</th></tr>
            @foreach ($doc['wifi'] as $wifi)
                <tr>
                    <td>{{ $wifi['ssid'] }}</td>
                    <td class="mono">{{ $wifi['interface'] }}</td>
                    <td class="mono">{{ $wifi['radio'] }}</td>
                    <td>{{ $wifi['network'] }}</td>
                    <td class="mono">{{ $wifi['vlan_id'] }}</td>
                    <td>{{ $wifi['security'] }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if ($liveCheck)
        <h2>{{ __('Live check (:date)', ['date' => \Illuminate\Support\Carbon::parse($liveCheck['checked_at'])->displayTz()->format('d M Y H:i')]) }}</h2>
        @if (! $liveCheck['success'])
            <p class="bad">{{ __('Could not read the router: :error', ['error' => $liveCheck['error']]) }}</p>
        @else
            <p>{{ $liveCheck['summary']['ok'] }} match, {{ $liveCheck['summary']['warning'] }} warning, {{ $liveCheck['summary']['problems'] }} different or missing.</p>
            <table>
                <tr><th>{{ __('Item') }}</th><th>{{ __('Check') }}</th><th>{{ __('Expected') }}</th><th>{{ __('On router') }}</th><th>{{ __('Result') }}</th></tr>
                @foreach ($liveCheck['checks'] as $check)
                    <tr>
                        <td>{{ $check['area'] }}</td>
                        <td>{{ $check['check'] }}</td>
                        <td class="mono">{{ $check['expected'] }}</td>
                        <td class="mono">{{ $check['actual'] }}</td>
                        <td class="{{ $check['status'] === 'ok' ? 'ok' : ($check['status'] === 'warning' ? 'warn' : 'bad') }}">{{ ['ok' => 'Match', 'warning' => 'Warning', 'missing' => 'Missing', 'mismatch' => 'Different'][$check['status']] ?? $check['status'] }}</td>
                    </tr>
                @endforeach
            </table>
        @endif
    @endif

    <p class="muted" style="margin-top: 6mm;">{{ __('Passwords, RADIUS secrets and API credentials are deliberately left out of this document.') }}</p>
</body>
</html>
