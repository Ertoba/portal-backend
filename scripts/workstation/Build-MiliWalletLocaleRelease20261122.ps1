[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$WorkspaceRoot,
    [Parameter(Mandatory = $true)][hashtable]$VersionCodes,
    [Parameter(Mandatory = $true)][hashtable]$PlayMaxVersionCodes,
    [string]$ReadelfPath = "$env:LOCALAPPDATA\Android\sdk\ndk\28.2.13676358\toolchains\llvm\prebuilt\windows-x86_64\bin\llvm-readelf.exe",
    [switch]$Resume,
    [switch]$VerifyOnly
)

$ErrorActionPreference = 'Stop'

function Assert-ReleaseVersionCodes([hashtable]$Versions, [hashtable]$Maximums) {
    $components = @('customer', 'vendor', 'delivery')
    foreach ($inputMap in @($Versions, $Maximums)) {
        if ($inputMap.Count -ne 3 -or @($inputMap.Keys | Where-Object { $_ -notin $components }).Count -ne 0) {
            throw 'Supply exactly customer, vendor, and delivery in both explicit version-code maps.'
        }
    }
    foreach ($component in $components) {
        $newCode = 0L
        $maximum = 0L
        if (-not [long]::TryParse([string]$Versions[$component], [ref]$newCode) -or
            -not [long]::TryParse([string]$Maximums[$component], [ref]$maximum) -or
            $newCode -lt 1 -or $newCode -gt 2100000000 -or $maximum -lt 0 -or $newCode -le $maximum) {
            throw "$component requires an explicit new version code above the freshly confirmed Play maximum."
        }
    }
}

function Get-ReleaseGitText([string]$Repository, [string[]]$Arguments) {
    $output = & git -C $Repository @Arguments
    if ($LASTEXITCODE -ne 0) { throw 'Release Git preflight failed.' }
    return ($output -join "`n").Trim()
}

function Assert-NoApkOutputs([string[]]$Directories) {
    foreach ($directory in $Directories) {
        if (-not (Test-Path -LiteralPath $directory -PathType Container)) { continue }
        $packages = @(Get-ChildItem -LiteralPath $directory -Recurse -File -Filter '*.apk*' |
            Where-Object { $_.Extension -in @('.apk', '.apks') })
        if ($packages.Count -ne 0) { throw 'AAB-only release violated: APK/APKS output exists in this production run.' }
    }
}

function Assert-ReleaseSet([string[]]$Actual, [string[]]$Expected, [string]$Label) {
    $actualSet = @($Actual | Sort-Object -Unique)
    $expectedSet = @($Expected | Sort-Object -Unique)
    if ($actualSet.Count -ne $expectedSet.Count -or
        @($actualSet | Where-Object { $_ -notin $expectedSet }).Count -ne 0) {
        throw "Compiled Customer AAB has unexpected $Label."
    }
}

function Assert-CustomerReleaseManifest([xml]$Manifest) {
    $ns = 'http://schemas.android.com/apk/res/android'
    $app = $Manifest.DocumentElement.SelectSingleNode('application')
    if ($null -eq $app -or $app.GetAttribute('name', $ns) -ne 'ge.mili.customer.MiliApplication') {
        throw 'Customer AAB is missing its pre-provider privacy Application.'
    }
    $forbidden = @('com.google.android.gms.permission.AD_ID', 'android.permission.ACCESS_ADSERVICES_AD_ID',
        'android.permission.ACCESS_ADSERVICES_ATTRIBUTION', 'android.permission.ACCESS_ADSERVICES_CUSTOM_AUDIENCE',
        'android.permission.ACCESS_ADSERVICES_TOPICS')
    foreach ($permission in $Manifest.DocumentElement.SelectNodes('uses-permission')) {
        if ($permission.GetAttribute('name', $ns) -in $forbidden) { throw 'Advertising permission survived into Customer AAB.' }
    }
    foreach ($setting in @('AutoInitEnabled', 'AutoLogAppEventsEnabled', 'AdvertiserIDCollectionEnabled',
        'AutoLogMetaDataEnabled', 'AutoLogProductImprovementEnabled')) {
        $metadataEntries = @($app.SelectNodes('meta-data') | Where-Object { $_.GetAttribute('name', $ns) -eq "com.facebook.sdk.$setting" })
        if ($metadataEntries.Count -ne 1 -or $metadataEntries[0].GetAttribute('value', $ns) -ne 'false') {
            throw "Customer compiled privacy flag is not disabled: $setting"
        }
    }
    $providers = @($app.SelectNodes('provider') | Where-Object {
        $_.GetAttribute('name', $ns) -eq 'com.facebook.internal.FacebookInitProvider'
    })
    if ($providers.Count -ne 1) { throw 'Customer auth plugin still requires its initialization provider.' }
    $activities = @($app.SelectNodes('activity'))
    $main = @($activities | Where-Object { $_.GetAttribute('name', $ns) -in @('.MainActivity', 'ge.mili.customer.MainActivity') })
    if ($main.Count -ne 1 -or $main[0].GetAttribute('exported', $ns) -ne 'true') { throw 'Customer MainActivity identity is unexpected.' }
    $verified = @($main[0].SelectNodes('intent-filter') | Where-Object { $_.GetAttribute('autoVerify', $ns) -eq 'true' })
    if ($verified.Count -ne 1) { throw 'Expected one Customer App Links filter.' }
    Assert-ReleaseSet -Actual @($verified[0].SelectNodes('action') | ForEach-Object { $_.GetAttribute('name', $ns) }) `
        -Expected @('android.intent.action.VIEW') -Label 'App Links action'
    Assert-ReleaseSet -Actual @($verified[0].SelectNodes('category') | ForEach-Object { $_.GetAttribute('name', $ns) }) `
        -Expected @('android.intent.category.DEFAULT', 'android.intent.category.BROWSABLE') -Label 'App Links categories'
    $data = @($verified[0].SelectNodes('data'))
    foreach ($rule in @(
        @{ attribute = 'scheme'; values = @('http', 'https') },
        @{ attribute = 'host'; values = @('mili.ge') },
        @{ attribute = 'path'; values = @('/', '/store', '/item-details', '/refer-and-earn') },
        @{ attribute = 'pathPrefix'; values = @('/store/', '/item-details/') }
    )) {
        $actual = @($data | ForEach-Object { $_.GetAttribute($rule.attribute, $ns) } | Where-Object { $_ })
        Assert-ReleaseSet -Actual $actual -Expected $rule.values -Label "App Links $($rule.attribute)"
    }
    foreach ($attribute in @('pathPattern', 'pathAdvancedPattern', 'pathSuffix', 'port')) {
        if (@($data | Where-Object { $_.HasAttribute($attribute, $ns) }).Count -ne 0) {
            throw 'Customer App Links must not capture arbitrary payment or backend paths.'
        }
    }
    $callback = @($activities | Where-Object {
        $_.GetAttribute('name', $ns) -eq 'com.aboutyou.dart_packages.sign_in_with_apple.SignInWithAppleCallback'
    })
    if ($callback.Count -ne 1 -or $callback[0].GetAttribute('exported', $ns) -ne 'true') { throw 'Apple callback activity is unexpected.' }
    $callbackData = @($callback[0].SelectNodes('intent-filter/data'))
    if ($callbackData.Count -ne 1 -or $callbackData[0].GetAttribute('scheme', $ns) -ne 'signinwithapple' -or
        $callbackData[0].GetAttribute('host', $ns) -ne 'callback') { throw 'Apple callback host/scheme is unexpected.' }
}

Assert-ReleaseVersionCodes -Versions $VersionCodes -Maximums $PlayMaxVersionCodes
if ($Resume -and $VerifyOnly) { throw 'Choose Resume for failed compilation or VerifyOnly for completed AAB post-checks, not both.' }
$physicalWorkspace = (Resolve-Path -LiteralPath $WorkspaceRoot).Path
. (Join-Path $PSScriptRoot 'Enter-MiliEnvironment.ps1') -WorkspaceRoot $physicalWorkspace
$workspace = $env:MILI_WORKSPACE
$components = @('customer', 'vendor', 'delivery')
$runId = '20261122-wallet-locale'
$runRoot = Join-Path $workspace "build-workspace\production\android\$runId"
$artifactRoot = Join-Path $workspace "artifacts\production\android\$runId"
$manifestPath = Join-Path $artifactRoot 'production-build-manifest.json'
$verificationPath = Join-Path $artifactRoot 'wallet-locale-release-verification.json'
$bundletool = Join-Path $workspace 'tools\bundletool\bundletool-all-1.18.3.jar'
$bundletoolHash = 'A099CFA1543F55593BC2ED16A70A7C67FE54B1747BB7301F37FDFD6D91028E29'
$sourceShas = @{}

# Preflight all three before any expensive compilation. Do not fetch, switch,
# commit, install, regenerate keys, or run simultaneous Android builds here.
foreach ($component in $components) {
    $repo = Join-Path $workspace "repos\$component-app"
    $head = Get-ReleaseGitText $repo @('rev-parse', 'HEAD')
    $live = Get-ReleaseGitText $repo @('ls-remote', '--exit-code', '--heads', 'origin', 'refs/heads/main')
    if ((Get-ReleaseGitText $repo @('branch', '--show-current')) -ne 'main' -or
        (Get-ReleaseGitText $repo @('status', '--porcelain', '--untracked-files=normal')) -or
        (Get-ReleaseGitText $repo @('rev-parse', 'origin/main')) -ne $head -or
        $live -notmatch ('^' + $head + '\s+refs/heads/main$')) {
        throw "$component must be clean main exactly matching stored and live origin/main before any release builds."
    }
    $sourceShas[$component] = $head
    $gradle = Get-Content -LiteralPath (Join-Path $repo 'android\gradle.properties') -Raw
    if ($gradle -notmatch '(?m)^org\.gradle\.workers\.max=1\s*$' -or
        $gradle -notmatch '(?m)^org\.gradle\.parallel=false\s*$') {
        throw "$component must retain the audited single-worker, non-parallel Android memory policy."
    }
}

# Reuse the dated, public verification of the existing Nov 7 upload certificates.
# These are not the different Play APP-signing certificates used by assetlinks.
$evidencePath = Join-Path $workspace 'repos\react-web\Documentation\operations\play-upload-20261111.json'
$uploadRecord = Get-Content -LiteralPath $evidencePath -Encoding UTF8 -Raw | ConvertFrom-Json
$evidence = @{}
foreach ($component in $components) {
    $records = @($uploadRecord.apps | Where-Object { $_.component -eq $component })
    if ($records.Count -ne 1 -or -not $records[0].registrationEvidence) { throw "$component verified Play upload-key evidence is missing." }
    $evidence[$component] = $records[0].registrationEvidence
}

$mutex = [Threading.Mutex]::new($false, 'MILI-WalletLocale-Production-Android-20261122')
$ownsMutex = $false
try {
    try { $ownsMutex = $mutex.WaitOne(0) } catch [Threading.AbandonedMutexException] { $ownsMutex = $true }
    if (-not $ownsMutex) { throw 'This dated AAB release is already running. Do not run parallel Android builds.' }
    Write-Host 'AAB_ONLY_RELEASE sequential=true apkGeneration=false debugDirectoriesUntouched=true'
    if (-not $VerifyOnly) {
        & (Join-Path $PSScriptRoot 'Build-MiliProductionAabs.ps1') `
            -WorkspaceRoot $physicalWorkspace -SigningRunId '20261107-upload-reset' -RunId $runId `
            -Components $components -VersionCodes $VersionCodes -PlayMaxVersionCodes $PlayMaxVersionCodes `
            -BundletoolJar $bundletool -BundletoolSha256 $bundletoolHash `
            -PlayRegistrationEvidence $evidence -Resume:$Resume
    }
    $built = Get-Content -LiteralPath $manifestPath -Encoding UTF8 -Raw | ConvertFrom-Json
    if ($built.status -ne 'verified-builds-complete' -or -not $built.safeToUploadAllToExistingPlayApps -or
        $built.runId -ne $runId -or $built.signingRunId -ne '20261107-upload-reset' -or
        @($built.components).Count -ne 3) { throw 'All three standard AAB production gates must pass before release post-checks.' }
    Assert-NoApkOutputs -Directories @($runRoot, $artifactRoot)
    $verification = [ordered]@{
        schemaVersion = 1; runId = $runId; status = 'post-checks-running'
        checkedAtUtc = [DateTimeOffset]::UtcNow.ToString('o'); aabOnly = $true
        apkGenerated = $false; debugBuildsOrInstallsPerformed = $false
        standardManifest = $manifestPath; productionWorkRoot = $runRoot; productionArtifactRoot = $artifactRoot
        publicUploadEvidence = $evidencePath; components = @(); safeToUploadAll = $false
        productionBackendDeploymentVerified = $false; devicePaymentFlowVerified = $false
        note = 'Build/signature/static checks only. Backend deployment and financial/device behavior require separate evidence before release submission.'
    }
    try {
        foreach ($component in $components) {
            $records = @($built.components | Where-Object { $_.component -eq $component })
            if ($records.Count -ne 1) { throw "$component requires exactly one verified final AAB." }
            $item = $records[0]
            $artifact = [IO.Path]::GetFullPath([string]$item.artifact)
            if ([IO.Path]::GetDirectoryName($artifact) -ne [IO.Path]::GetFullPath($artifactRoot) -or
                [IO.Path]::GetExtension($artifact) -ne '.aab' -or $item.sha -ne $sourceShas[$component] -or
                $item.package -ne "ge.mili.$component" -or $item.versionCode -ne $VersionCodes[$component] -or
                $item.confirmedPlayMaximumVersionCode -ne $PlayMaxVersionCodes[$component] -or
                -not $item.safeToUploadToExistingPlayApp -or $item.registrationStatus -ne 'registered-verified' -or
                (Get-FileHash -LiteralPath $artifact -Algorithm SHA256).Hash -ne $item.sha256) {
                throw "$component final bundle does not match this explicit current-main release plan."
            }
            # Never construct APKs for alignment checks: ELF64/AAB intent only.
            $reportRoot = Join-Path $runRoot "$component\verification-16kb"
            if ($VerifyOnly -and (Test-Path -LiteralPath $reportRoot)) {
                $static = Get-Content -LiteralPath (Join-Path $reportRoot '16kb-static-report.json') -Raw | ConvertFrom-Json
            } else {
                $static = & (Join-Path $PSScriptRoot 'Test-MiliAndroid16Kb.ps1') `
                    -WorkspaceRoot $physicalWorkspace -BundlePath $artifact -ReportDirectory $reportRoot `
                    -ReadelfPath $ReadelfPath -BundletoolJar $bundletool -BundletoolSha256 $bundletoolHash
            }
            if (-not $static.staticElfPass -or $static.bundleSha256 -ne $item.sha256 -or
                $static.apkZipAlignmentVerified -or $static.runtime16KbTested) {
                throw "$component static 16KB report is missing, stale, failed, or overstates its verification scope."
            }
            if ($component -eq 'customer') {
                $java = Join-Path $env:ProgramFiles 'Android\Android Studio\jbr\bin\java.exe'
                $xmlText = & $java "-Djava.io.tmpdir=$env:TEMP" -jar $bundletool dump manifest "--bundle=$artifact" --module=base
                if ($LASTEXITCODE -ne 0) { throw 'Cannot inspect the Customer compiled release manifest.' }
                Assert-CustomerReleaseManifest -Manifest ([xml]($xmlText -join "`n"))
            }
            $verification.components += [ordered]@{
                component = $component; sha = $item.sha; versionCode = $item.versionCode
                artifact = $artifact; sha256 = $item.sha256; staticElf64Pass = $true
                static16KbReport = Join-Path $reportRoot '16kb-static-report.json'
                packagingIntent = $static.packagingIntent; apkZipAlignmentVerified = $false; runtime16KbTested = $false
                customerCompiledPrivacyAndAppLinksVerified = ($component -eq 'customer')
            }
        }
        Assert-NoApkOutputs -Directories @($runRoot, $artifactRoot)
        $verification.status = 'verified-aab-only-builds-complete'
        $verification.safeToUploadAll = $true
        $verification.completedAtUtc = [DateTimeOffset]::UtcNow.ToString('o')
    }
    catch {
        $verification.status = 'post-checks-failed'
        $verification.failedAtUtc = [DateTimeOffset]::UtcNow.ToString('o')
        throw
    }
    finally { $verification | ConvertTo-Json -Depth 10 | Set-Content -LiteralPath $verificationPath -Encoding UTF8 }
    Write-Host "WALLET_LOCALE_AABS_ONLY_VERIFIED manifest=$verificationPath backendDeploymentAndDeviceGates=separate"
}
finally {
    if ($ownsMutex) { $mutex.ReleaseMutex() }
    $mutex.Dispose()
}
