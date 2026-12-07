$ErrorActionPreference = 'Stop'
$junction = 'C:\laragon\www\mi-pro'
$target   = Split-Path -Parent $PSScriptRoot   # project folder = parent of scripts\ (no hard-coded drive)
$vhost    = 'C:\laragon\etc\apache2\sites-enabled\mi-pro.test.conf'

if (-not (Test-Path $junction)) {
    New-Item -ItemType Junction -Path $junction -Target $target | Out-Null
    Write-Output "CREATED JUNCTION: $junction -> $target"
} else {
    $current = (Get-Item $junction).Target
    Write-Output "JUNCTION ALREADY EXISTS: $junction -> $current"
    if ("$current" -ne $target) { Write-Warning "Junction points to $current, not $target. Re-create it to serve this copy." }
}

$conf = @"
<VirtualHost *:80>
    DocumentRoot "C:/laragon/www/mi-pro/public"
    ServerName mi-pro.test
    ServerAlias *.mi-pro.test
    <Directory "C:/laragon/www/mi-pro/public">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
"@
[System.IO.File]::WriteAllText($vhost, $conf, (New-Object System.Text.UTF8Encoding($false)))
Write-Output "WROTE APACHE VHOST: $vhost"

# Validate Apache config syntax
$httpd = 'C:\laragon\bin\apache\httpd-2.4.71-261112-Win64-VS18\bin\httpd.exe'
if (Test-Path $httpd) {
    # httpd prints "Syntax OK" on stderr; under 'Stop' PowerShell 5.1 would treat that as a terminating error.
    $prevEap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    $out = & $httpd -t 2>&1 | ForEach-Object { "$_" }
    $ErrorActionPreference = $prevEap
    Write-Output ("APACHE SYNTAX CHECK: " + ($out -join ' '))
}

# Check if hosts file has mi-pro.test
$hosts = Get-Content 'C:\Windows\System32\drivers\etc\hosts' -ErrorAction SilentlyContinue
if ($hosts -match 'mi-pro\.test') {
    Write-Output "HOSTS ENTRY: already present"
} else {
    Write-Output "HOSTS ENTRY: run Laragon Reload (as Admin) to auto-add 127.0.0.1 mi-pro.test"
}
