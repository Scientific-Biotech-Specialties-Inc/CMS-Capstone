<#
.SYNOPSIS
Roll out, warm up, smoke-test, and revert scale on Azure Container Apps without Entra ID OIDC.
Requires an active `az login` session against the target Azure student subscription.
#>
param(
    [string]$Sha = '',
    [string]$ResourceGroup = 'rg-capstone',
    [string]$Registry = 'ghcr.io/scientific-biotech-specialties-inc',
    [ValidateSet(-1, 0, 1)]
    [int]$MinReplicas = 1,
    [switch]$SmokeOnly,
    [switch]$RevertOnly
)

$ErrorActionPreference = 'Stop'

$Apps = @(
    'vendor-management',
    'contract-management',
    'search',
    'notification',
    'ai-service',
    'analytics-service',
    'cms-web'
)

function Invoke-SmokeTests {
    param([string]$BaseUrl)

    $routes = @(
        '/cms/',
        '/api/vendor/up',
        '/api/contract/up',
        '/api/search/up',
        '/api/notification/up',
        '/api/ai/up',
        '/api/analytics/up'
    )

    foreach ($pass in 1, 2) {
        Write-Host "`n--- Smoke pass $pass ($BaseUrl) ---"
        foreach ($route in $routes) {
            $sw = [System.Diagnostics.Stopwatch]::StartNew()
            $resp = Invoke-WebRequest -Uri "$BaseUrl$route" -UseBasicParsing -TimeoutSec 60
            $sw.Stop()
            if ($resp.StatusCode -ne 200) {
                throw "Smoke check failed: $route returned HTTP $($resp.StatusCode)"
            }
            Write-Host ("{0,-24} HTTP {1} ({2} ms)" -f $route, $resp.StatusCode, $sw.ElapsedMilliseconds)
        }
    }
}

function Assert-ContractStorageMount {
    param([string]$Group, [switch]$WarnOnly)

    $mountJson = az containerapp show -g $Group -n contract-management `
        --query "properties.template.containers[0].volumeMounts[?mountPath=='/var/www/html/storage/app']" -o json | ConvertFrom-Json
    $volJson = az containerapp show -g $Group -n contract-management `
        --query "properties.template.volumes[?storageType=='AzureFile']" -o json | ConvertFrom-Json
    $ok = ($mountJson -and @($mountJson).Count -gt 0 -and $volJson -and @($volJson).Count -gt 0)
    if (-not $ok) {
        $msg = "contract-management is missing an AzureFile volume mount at /var/www/html/storage/app; rolling out would wipe uploaded PDFs."
        if ($WarnOnly) { Write-Warning $msg } else { throw $msg }
    } else {
        Write-Host "Storage guard OK: contract-management mounts AzureFile ($($volJson[0].storageName)) at /var/www/html/storage/app."
    }
}

$fqdn = az containerapp show -g $ResourceGroup -n cms-web --query properties.configuration.ingress.fqdn -o tsv
if (-not $fqdn) {
    throw "Could not resolve cms-web FQDN in resource group '$ResourceGroup'. Run 'az login' first."
}
$baseUrl = "https://$fqdn"

if ($RevertOnly) {
    foreach ($app in $Apps) {
        Write-Host "Setting min-replicas=0 on $app..."
        az containerapp update -g $ResourceGroup -n $app --min-replicas 0 -o none
    }
    $clamExists = az containerapp show -g $ResourceGroup -n clamav --query name -o tsv 2>$null
    if ($clamExists) {
        Write-Host "Setting min-replicas=0 on clamav..."
        az containerapp update -g $ResourceGroup -n clamav --min-replicas 0 -o none
    }
    Write-Host "`nAll apps reverted to min-replicas=0."
    exit 0
}

if (-not $SmokeOnly) {
    Assert-ContractStorageMount -Group $ResourceGroup
    if (-not $Sha) {
        $Sha = (git rev-parse HEAD).Trim()
        Write-Host "Using local HEAD SHA: $Sha"
    }

    foreach ($app in $Apps) {
        $imageKey = if ($app -eq 'cms-web') { 'web' } else { $app }
        $image = "$Registry/cms-${imageKey}:${Sha}"
        Write-Host "Updating $app -> $image ..."
        if ($MinReplicas -ge 0) {
            az containerapp update -g $ResourceGroup -n $app --image $image --min-replicas $MinReplicas -o none
        } else {
            az containerapp update -g $ResourceGroup -n $app --image $image -o none
        }
    }

    $wfFlag = az containerapp show -g $ResourceGroup -n contract-management `
        --query "properties.template.containers[0].env[?name=='WORKFLOW_ENGINE_ENABLED'].value | [0]" -o tsv
    if ($wfFlag -ne 'true') {
        Write-Warning "WORKFLOW_ENGINE_ENABLED on contract-management is '$wfFlag' (expected 'true' for workflow tracking on new contracts)."
    }
}

Assert-ContractStorageMount -Group $ResourceGroup -WarnOnly:([bool]$SmokeOnly)
Invoke-SmokeTests -BaseUrl $baseUrl

Write-Host @"

=== Next: Seed dummy data (run in order) ===
1. Look up live Manager role ID from auth-service, then run on contract-management:
   az containerapp exec -g $ResourceGroup -n contract-management --command "php artisan db:seed --class='Database\Seeders\ContractLookupSeeder' --force"
   az containerapp exec -g $ResourceGroup -n contract-management --command "SEED_WORKFLOW_ROLE_ID=<MANAGER_ROLE_ID> php artisan db:seed --class='Database\Seeders\WorkflowTestSeeder' --force"
   az containerapp exec -g $ResourceGroup -n contract-management --command "php artisan db:seed --class='Database\Seeders\ContractSimulationSeeder' --force"
   az containerapp exec -g $ResourceGroup -n contract-management --command "php artisan db:seed --class='Database\Seeders\WorkflowDemoSeeder' --force"

2. Run sibling service seeders:
   az containerapp exec -g $ResourceGroup -n vendor-management --command "php artisan db:seed --class='Database\Seeders\PrsInstitutionSimulationSeeder' --force"
   az containerapp exec -g $ResourceGroup -n vendor-management --command "php artisan db:seed --class='Database\Seeders\VendorEmailSeeder' --force"
   az containerapp exec -g $ResourceGroup -n analytics-service --command "php artisan db:seed --class='Database\Seeders\AnalyticsHistorySeeder' --force"
   az containerapp exec -g $ResourceGroup -n ai-service --command "php artisan db:seed --class='Database\Seeders\PlaybookClauseSeeder' --force"

3. When finished testing, revert scale-to-zero to save credits:
   .\scripts\deploy-azure.ps1 -ResourceGroup $ResourceGroup -RevertOnly
"@
