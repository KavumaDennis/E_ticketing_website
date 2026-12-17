# Starts the local LiveKit WebRTC SFU for Akavaako PULSE & Calls.
# Automatically detects the active LAN IPv4 so physical phones on Wi-Fi can connect.
$ErrorActionPreference = 'Stop'
$scriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$exe = Join-Path $scriptDir 'livekit-server.exe'

if (-not (Test-Path $exe)) {
  Write-Error "livekit-server.exe not found in $scriptDir"
  exit 1
}

$lanIp = (Get-NetIPAddress -AddressFamily IPv4 | Where-Object {
  $_.IPAddress -notlike '127.*' -and
  $_.IPAddress -notlike '169.254.*' -and
  $_.PrefixOrigin -ne 'WellKnown' -and
  $_.InterfaceAlias -match 'Wi-Fi|Ethernet'
} | Select-Object -First 1 -ExpandProperty IPAddress)

$argsList = @('--dev', '--bind', '0.0.0.0')
if ($lanIp) {
  $argsList += @('--node-ip', $lanIp)
  Write-Host "Starting LiveKit server on 0.0.0.0:7880 (advertising LAN node IP $lanIp)..."
} else {
  Write-Host "Starting LiveKit server on 0.0.0.0:7880..."
}

& $exe @argsList
