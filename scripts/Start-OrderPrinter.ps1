param(
    [Parameter(Mandatory = $true)][uri]$SiteUrl,
    # Optional: the printer chosen in the back-office (« Impression des commandes ») takes precedence.
    [string]$PrinterName,
    [ValidateSet(58, 80)][int]$WidthMm = 80,
    [string]$Token = $env:RESTAURANT_PRINT_TOKEN,
    [switch]$ReportStatus
)

$ErrorActionPreference = 'Stop'
# Windows PowerShell 5.1 may still offer only TLS 1.0/1.1, which most hosts (OVH included) refuse.
[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
if ($SiteUrl.Scheme -ne 'https') { throw "Utilisez l'adresse HTTPS du site pour protéger le jeton d'impression." }
if ($Token.Length -lt 32) { throw 'Définissez RESTAURANT_PRINT_TOKEN (32 caractères minimum) sur ce poste.' }
Add-Type -AssemblyName System.Drawing
Add-Type -Path (Join-Path $PSScriptRoot 'Print-Ticket.cs') -ReferencedAssemblies System.Drawing

# One printing agent per Windows session; the server also claims jobs atomically.
$printerMutex = New-Object System.Threading.Mutex($false, 'Local\SithinemOrderPrinter')
if (!$printerMutex.WaitOne(0)) { throw "Un poste d'impression Sithinem est déjà lancé dans cette session." }
$printerState = Join-Path $env:LOCALAPPDATA 'SithinemPrinter'
New-Item -ItemType Directory -Path $printerState -Force | Out-Null
$pendingFile = Join-Path $printerState 'pending-ack.json'
$apiBase = $SiteUrl.AbsoluteUri.TrimEnd('/') + '/api/printing'
$headers = @{ Authorization = "Bearer $Token"; Accept = 'application/json' }

# Windows printers offered in the back-office list, refreshed every minute.
function Get-PrinterNames {
    @([System.Drawing.Printing.PrinterSettings]::InstalledPrinters | ForEach-Object { [string]$_ } | Select-Object -First 50)
}
$printersReportedAt = [DateTime]::MinValue

# Plain-French reason for a failed call to the site, so the window says what to fix.
function Get-SiteError($failure) {
    $response = $failure.Exception.Response
    $status = if ($response) { [int]$response.StatusCode } else { 0 }
    switch ($status) {
        401 { return "Clé refusée par le site (erreur 401) : la clé du PC doit être identique à RESTAURANT_PRINT_TOKEN dans le .env du site. Après une modification du .env, lancez « php artisan config:clear » sur le serveur." }
        404 { return "Adresse introuvable (erreur 404) : vérifiez l'adresse du site dans site.txt, et que le site est bien à jour." }
        419 { return "Requête refusée (erreur 419) : vérifiez l'adresse du site (sans /admin ni autre chemin)." }
        429 { return "Trop de requêtes (erreur 429) : un autre poste d'impression utilise peut-être la même clé." }
        500 { return "Erreur du site (erreur 500) : la mise à jour n'est peut-être pas terminée. Lancez « php artisan migrate » sur le serveur et consultez storage/logs/laravel.log." }
        503 { return "Impression non configurée sur le site ou site en maintenance (erreur 503) : vérifiez RESTAURANT_PRINT_TOKEN (32 caractères minimum) dans le .env, puis « php artisan config:clear »." }
        0 { return "Site injoignable : vérifiez la connexion Internet du PC et l'adresse du site. Détail : $($failure.Exception.Message)" }
        default { return "Le site a répondu par une erreur $status. Détail : $($failure.Exception.Message)" }
    }
}

function Save-Pending($entry) {
    $temporary = Join-Path $printerState 'pending-ack.tmp'
    $entry | ConvertTo-Json -Depth 5 | Set-Content -LiteralPath $temporary -Encoding UTF8
    Move-Item -LiteralPath $temporary -Destination $pendingFile -Force
}

try {
    if ($PrinterName) { Write-Host "Impression Sithinem active (imprimante de secours : $PrinterName, $WidthMm mm). Ctrl+C pour arrêter." }
    else { Write-Host "Impression Sithinem active. Choisissez l'imprimante dans l'administration du site. Ctrl+C pour arrêter." }
    while ($true) {
        try {
            # A persisted acknowledgement is retried without printing the ticket again.
            if (Test-Path -LiteralPath $pendingFile) {
                $pending = Get-Content -LiteralPath $pendingFile -Raw -Encoding UTF8 | ConvertFrom-Json
                if ($pending.site -ne $apiBase) { throw "Un ticket d'un autre site attend sa confirmation. Relancez avec son adresse." }
                $body = @{ token = $pending.token; success = $pending.success; error = $pending.error } | ConvertTo-Json
                Invoke-RestMethod -Method Post -Uri "$apiBase/jobs/$($pending.id)/acknowledge" -Headers $headers -ContentType 'application/json' -Body ([Text.Encoding]::UTF8.GetBytes($body)) -TimeoutSec 30 | Out-Null
                Remove-Item -LiteralPath $pendingFile
            }
            # Without a fallback printer, the server keeps tickets queued until one is chosen in the back-office.
            $claim = @{ fallback = [bool]$PrinterName }
            if (((Get-Date) - $printersReportedAt).TotalSeconds -ge 60) {
                # @() keeps a single printer as a JSON array.
                $claim.printers = @(Get-PrinterNames)
            }
            $claimBody = [Text.Encoding]::UTF8.GetBytes(($claim | ConvertTo-Json -Depth 3))
            $response = Invoke-RestMethod -Method Post -Uri "$apiBase/claim" -Headers $headers -ContentType 'application/json' -Body $claimBody -TimeoutSec 30
            if ($claim.ContainsKey('printers')) { $printersReportedAt = Get-Date }
            if ($ReportStatus) { Write-Host 'SITHINEM_CONNECTED' }
            if ($null -eq $response.job) { Start-Sleep -Seconds 5; continue }
            $job = $response.job
            $targetPrinter = if ($job.printer) { [string]$job.printer } else { $PrinterName }
            $targetWidth = if ($job.width -in 58, 80) { [int]$job.width } else { $WidthMm }
            $pending = @{ site = $apiBase; id = $job.id; token = $job.token; success = $false; error = "Envoi interrompu. Vérifiez le ticket sur l'imprimante avant toute relance." }
            Save-Pending $pending
            try {
                if (!$targetPrinter) { throw 'no-printer' }
                if ($job.tickets) {
                    # Two copies per order: kitchen, then dining room (with boxes to tick).
                    foreach ($ticket in @($job.tickets)) {
                        [string[]]$lineTexts = @($ticket.lines | ForEach-Object { [string]$_.text })
                        [string[]]$lineStyles = @($ticket.lines | ForEach-Object { [string]$_.style })
                        [SithinemTicketPrinter]::PrintLines($targetPrinter, $targetWidth, [string]$ticket.title, $lineTexts, $lineStyles)
                    }
                } elseif ($job.lines) {
                    # Styled lines (larger pickup time and order number, bold dishes); plain text otherwise.
                    [string[]]$lineTexts = @($job.lines | ForEach-Object { [string]$_.text })
                    [string[]]$lineStyles = @($job.lines | ForEach-Object { [string]$_.style })
                    [SithinemTicketPrinter]::PrintLines($targetPrinter, $targetWidth, $job.title, $lineTexts, $lineStyles)
                } else {
                    [SithinemTicketPrinter]::Print($targetPrinter, $targetWidth, $job.title, $job.text)
                }
                $pending.success = $true
                $pending.error = $null
                Write-Host "Ticket $($job.id) transmis à $targetPrinter."
            } catch {
                $pending.error = if (!$targetPrinter) { "Aucune imprimante choisie : sélectionnez-la dans « Impression des commandes » puis relancez." } else { "Le pilote de « $targetPrinter » n'a pas confirmé l'envoi. Vérifiez la connexion et la file Windows avant de relancer." }
                Write-Warning $pending.error
            }
            Save-Pending $pending
            # Keep below the API rate limit even during a large batch.
            Start-Sleep -Seconds 2
        } catch {
            Write-Warning ("$(Get-Date -Format 'HH:mm:ss') " + (Get-SiteError $_))
            Write-Warning 'Nouvelle tentative dans 10 secondes ; aucun ticket ne sera réimprimé automatiquement.'
            Start-Sleep -Seconds 10
        }
    }
} finally {
    $printerMutex.ReleaseMutex()
    $printerMutex.Dispose()
}
