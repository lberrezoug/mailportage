<#
.SYNOPSIS
  Prepares a Microsoft 365 organisation for a mailbox migration with MailPortage.

.DESCRIPTION
  Run by an administrator of the organisation, in PowerShell 7. It
    1. registers an application used only for this migration,
    2. gives it the permission IMAP.AccessAsApp,
    3. lets it open the mailboxes of the list, and no other,
    4. turns IMAP on for these mailboxes,
    5. shows the three values to copy into MailPortage.
  Run it again with a longer list and -AppId to add mailboxes: nothing is created twice.
  When the migration is over, run it with -Remove.

.EXAMPLE
  ./microsoft365.ps1 -Mailboxes ./mailboxes.txt
.EXAMPLE
  ./microsoft365.ps1 -Mailboxes ./longer-list.txt -AppId 11111111-2222-3333-4444-555555555555
.EXAMPLE
  ./microsoft365.ps1 -Remove
#>
[CmdletBinding(DefaultParameterSetName = 'Prepare')]
param(
  # Text file with one address per line, or a CSV file with a column named "email".
  [Parameter(Mandatory, ParameterSetName = 'Prepare')] [string] $Mailboxes,
  [Parameter(ParameterSetName = 'Prepare')] [ValidateRange(1, 365)] [int] $SecretDays = 60,
  [Parameter(ParameterSetName = 'Prepare')] [switch] $NewSecret,
  # Application (client) ID shown by the first run. A name is not enough: anyone in
  # the organisation may have registered an application with the same one.
  [Parameter(ParameterSetName = 'Prepare')] [guid] $AppId,
  [Parameter(Mandatory, ParameterSetName = 'Remove')] [switch] $Remove,
  [string] $Name = 'MailPortage migration'
)
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

foreach ($module in 'Microsoft.Graph.Applications', 'ExchangeOnlineManagement') {
  if (-not (Get-Module -ListAvailable -Name $module)) {
    Write-Host "Installing the module $module for the current user..."
    Install-Module -Name $module -Scope CurrentUser -Force
  }
}

Connect-MgGraph -Scopes 'Application.ReadWrite.All', 'AppRoleAssignment.ReadWrite.All' -NoWelcome
Connect-ExchangeOnline -ShowBanner:$false
$directory = (Get-MgContext).TenantId
$filter = if ($AppId) { "appId eq '$AppId'" } else { "displayName eq '$($Name -replace "'", "''")'" }
$apps = @(Get-MgApplication -Filter $filter)
if ($AppId -and $apps.Count -eq 0) { throw "No application has the identifier $AppId." }
if (-not $Remove -and -not $AppId -and $apps.Count -gt 0) {
  throw "An application named '$Name' already exists. If you created it with this script, run it again with -AppId and the Application (client) ID that was shown. Otherwise choose another name with -Name."
}
if ($apps.Count -gt 1) { throw "Several applications are named '$Name'. Use -Name to choose another name." }
$app = if ($apps.Count -eq 1) { $apps[0] } else { $null }

if ($Remove) {
  if (-not $app) { Write-Host "No application named '$Name': nothing to remove."; return }
  $principal = @(Get-ServicePrincipal | Where-Object { $_.AppId -eq $app.AppId })
  foreach ($p in $principal) { Remove-ServicePrincipal -Identity $p.ObjectId -Confirm:$false }
  Remove-MgApplication -ApplicationId $app.Id
  Write-Host 'The application and its access are removed. IMAP was left as it is on the mailboxes.'
  return
}

$lines = if ([IO.Path]::GetExtension($Mailboxes) -eq '.csv') { (Import-Csv -Path $Mailboxes).email } else { Get-Content -Path $Mailboxes }
$list = @($lines | ForEach-Object { "$_".Trim() } | Where-Object { $_ -match '^[^@\s]+@[^@\s]+$' } | Sort-Object -Unique)
if ($list.Count -eq 0) { throw "No address found in $Mailboxes." }

# The permission is looked up by name: its identifier is not written here.
$exchange = Get-MgServicePrincipal -Filter "appId eq '00000002-0000-0ff1-ce00-000000000000'"
$permission = $exchange.AppRoles | Where-Object { $_.Value -eq 'IMAP.AccessAsApp' }
if (-not $permission) { throw 'Exchange Online is not available in this organisation.' }

$created = $false
if (-not $app) {
  $access = @{ ResourceAppId = $exchange.AppId; ResourceAccess = @(@{ Id = $permission.Id; Type = 'Role' }) }
  $app = New-MgApplication -DisplayName $Name -SignInAudience 'AzureADMyOrg' -RequiredResourceAccess @($access)
  $created = $true
}
$principal = Get-MgServicePrincipal -Filter "appId eq '$($app.AppId)'"
if (-not $principal) { $principal = New-MgServicePrincipal -AppId $app.AppId }

$granted = @(Get-MgServicePrincipalAppRoleAssignment -ServicePrincipalId $principal.Id | Where-Object { $_.AppRoleId -eq $permission.Id })
if ($granted.Count -eq 0) {
  $grant = @{ PrincipalId = $principal.Id; ResourceId = $exchange.Id; AppRoleId = $permission.Id }
  New-MgServicePrincipalAppRoleAssignment -ServicePrincipalId $principal.Id -BodyParameter $grant | Out-Null
}

# Exchange needs the Object ID of the enterprise application, not of the registration.
if (-not (Get-ServicePrincipal | Where-Object { $_.AppId -eq $app.AppId })) {
  New-ServicePrincipal -AppId $app.AppId -ObjectId $principal.Id -DisplayName $Name | Out-Null
}

$failed = @()
foreach ($mailbox in $list) {
  try {
    Set-CASMailbox -Identity $mailbox -ImapEnabled $true -WarningAction SilentlyContinue
    Add-MailboxPermission -Identity $mailbox -User $principal.Id -AccessRights FullAccess -AutoMapping $false -WarningAction SilentlyContinue | Out-Null
    Write-Host "  ready   $mailbox"
  } catch {
    $failed += $mailbox
    Write-Host "  FAILED  $mailbox : $($_.Exception.Message)"
  }
}

Write-Host ''
Write-Host "$($list.Count - $failed.Count) mailboxes ready, $($failed.Count) failed."
Write-Host 'Copy these values into MailPortage:'
Write-Host "  Directory (tenant) ID    $directory"
Write-Host "  Application (client) ID  $($app.AppId)"
if ($created -or $NewSecret) {
  $credential = @{ DisplayName = 'MailPortage'; EndDateTime = (Get-Date).ToUniversalTime().AddDays($SecretDays) }
  $old = @(if (-not $created) { (Get-MgApplication -ApplicationId $app.Id).PasswordCredentials })
  $secret = Add-MgApplicationPassword -ApplicationId $app.Id -PasswordCredential $credential
  foreach ($o in $old) { Remove-MgApplicationPassword -ApplicationId $app.Id -KeyId $o.KeyId }
  if ($old.Count) { Write-Host "  Earlier secrets          removed ($($old.Count))" }
  Write-Host "  Secret value             $($secret.SecretText)"
  Write-Host "The secret is shown only once and expires in $SecretDays days. Do not send it by email."
} else {
  Write-Host '  Secret value             unchanged (use -NewSecret for a new one)'
}
Write-Host 'Microsoft can take up to an hour to apply these rights.'
