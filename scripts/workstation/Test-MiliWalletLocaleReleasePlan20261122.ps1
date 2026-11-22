[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
$target = Join-Path $PSScriptRoot 'Build-MiliWalletLocaleRelease20261122.ps1'
$parseErrors = $null
$tokens = $null
$ast = [Management.Automation.Language.Parser]::ParseFile($target, [ref]$tokens, [ref]$parseErrors)
if ($parseErrors.Count) { throw 'Dated release plan has PowerShell syntax errors.' }

# Load only the reviewed pure validator definitions, never the executable plan.
# No Flutter, Gradle, key access, APK fixture generation, or filesystem writes.
foreach ($name in @('Assert-ReleaseVersionCodes', 'Assert-ReleaseSet', 'Assert-CustomerReleaseManifest')) {
    $definitions = @($ast.FindAll({ param($node)
        $node -is [Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq $name
    }, $true))
    if ($definitions.Count -ne 1) { throw "Missing unique release validator: $name" }
    . ([scriptblock]::Create($definitions[0].Extent.Text))
}
$passed = 0
function Assert-Rejected([scriptblock]$Action, [string]$Label) {
    $rejected = $false
    try { & $Action } catch { $rejected = $true }
    if (-not $rejected) { throw "Unsafe synthetic release input was accepted: $Label" }
    $script:passed++
}

# Synthetic version fixtures only: real Console maxima remain mandatory inputs.
Assert-ReleaseVersionCodes @{ customer = 58; vendor = 40; delivery = 43 } @{ customer = 57; vendor = 39; delivery = 42 }
$passed++
Assert-Rejected { Assert-ReleaseVersionCodes @{ customer = 58; vendor = 40 } @{ customer = 57; vendor = 39; delivery = 42 } } 'missing component'
Assert-Rejected { Assert-ReleaseVersionCodes @{ customer = 58; vendor = 40; courier = 43 } @{ customer = 57; vendor = 39; delivery = 42 } } 'unknown component'
Assert-Rejected { Assert-ReleaseVersionCodes @{ customer = 57; vendor = 40; delivery = 43 } @{ customer = 57; vendor = 39; delivery = 42 } } 'reused Play code'
Assert-Rejected { Assert-ReleaseVersionCodes @{ customer = 58; vendor = 40; delivery = 0 } @{ customer = 57; vendor = 39; delivery = 0 } } 'zero version'
Assert-Rejected { Assert-ReleaseVersionCodes @{ customer = 58; vendor = 40; delivery = 43.5 } @{ customer = 57; vendor = 39; delivery = 42 } } 'fractional version'
Assert-Rejected { Assert-ReleaseVersionCodes @{ customer = 'unknown'; vendor = 40; delivery = 43 } @{ customer = 57; vendor = 39; delivery = 42 } } 'non-numeric version'
Assert-Rejected { Assert-ReleaseVersionCodes @{ customer = 2100000001; vendor = 40; delivery = 43 } @{ customer = 57; vendor = 39; delivery = 42 } } 'Play code limit'
Assert-Rejected { Assert-ReleaseVersionCodes @{ customer = 58; vendor = 40; delivery = 43 } @{ customer = -1; vendor = 39; delivery = 42 } } 'negative maximum'

$metadata = foreach ($setting in @('AutoInitEnabled', 'AutoLogAppEventsEnabled', 'AdvertiserIDCollectionEnabled',
    'AutoLogMetaDataEnabled', 'AutoLogProductImprovementEnabled')) {
    '<meta-data android:name="com.facebook.sdk.' + $setting + '" android:value="false" />'
}
$fixture = @"
<manifest xmlns:android="http://schemas.android.com/apk/res/android" package="ge.mili.customer">
  <application android:name="ge.mili.customer.MiliApplication">
    $($metadata -join "`n")
    <provider android:name="com.facebook.internal.FacebookInitProvider" />
    <activity android:name="ge.mili.customer.MainActivity" android:exported="true">
      <intent-filter android:autoVerify="true">
        <action android:name="android.intent.action.VIEW" />
        <category android:name="android.intent.category.DEFAULT" />
        <category android:name="android.intent.category.BROWSABLE" />
        <data android:scheme="http" /><data android:scheme="https" /><data android:host="mili.ge" />
        <data android:path="/" /><data android:path="/store" /><data android:path="/item-details" />
        <data android:path="/refer-and-earn" /><data android:pathPrefix="/store/" /><data android:pathPrefix="/item-details/" />
      </intent-filter>
    </activity>
    <activity android:name="com.aboutyou.dart_packages.sign_in_with_apple.SignInWithAppleCallback" android:exported="true">
      <intent-filter><data android:scheme="signinwithapple" android:host="callback" /></intent-filter>
    </activity>
  </application>
</manifest>
"@
Assert-CustomerReleaseManifest ([xml]$fixture)
$passed++
Assert-Rejected { Assert-CustomerReleaseManifest ([xml]($fixture.Replace('android:pathPrefix="/store/"', 'android:pathPrefix="/"'))) } 'all-path URL capture'
Assert-Rejected { Assert-CustomerReleaseManifest ([xml]($fixture.Replace('android:host="mili.ge"', 'android:host="*.mili.ge"'))) } 'wildcard domain'
Assert-Rejected { Assert-CustomerReleaseManifest ([xml]($fixture.Replace('android:path="/refer-and-earn"', 'android:path="/payment"'))) } 'payment URL capture'
Assert-Rejected { Assert-CustomerReleaseManifest ([xml]($fixture.Replace('android:value="false"', 'android:value="true"'))) } 'privacy regression'
Assert-Rejected { Assert-CustomerReleaseManifest ([xml]($fixture.Replace('<application', '<uses-permission android:name="com.google.android.gms.permission.AD_ID" /><application'))) } 'advertising permission'
Assert-Rejected { Assert-CustomerReleaseManifest ([xml]($fixture.Replace('android:host="callback"', 'android:host="other"'))) } 'Apple callback host'
Assert-Rejected { Assert-CustomerReleaseManifest ([xml]($fixture.Replace('com.facebook.internal.FacebookInitProvider', 'other.Provider'))) } 'missing required provider'

$source = Get-Content -LiteralPath $target -Raw
$runner = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'Build-MiliProductionAabs.ps1') -Raw
$staticCheck = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'Test-MiliAndroid16Kb.ps1') -Raw
if ($source -notmatch "20261122-wallet-locale" -or $source -notmatch "20261107-upload-reset" -or
    $source -notmatch 'Assert-NoApkOutputs' -or $source -notmatch 'Test-MiliAndroid16Kb.ps1' -or
    $runner -notmatch "'build', 'appbundle', '--release', '--no-pub'") { throw 'Required AAB release gates are missing.' }
if (($source + $runner + $staticCheck) -match "(?:'build'\s*,\s*'apk'|build-apks|Build-MiliDebugApps|Install-MiliAabPayloadOnDevice|New-MiliUploadKeys)") {
    throw 'AAB-only release unexpectedly references APK, install, debug-build or key-generation execution.'
}
$passed++
Write-Host "WALLET_LOCALE_RELEASE_PLAN_TESTS_PASSED=$passed actualBuilds=0 apkFilesCreated=0"
