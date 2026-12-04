# ==============================================================================
# 报工系统 · 一键打包发布工具（主程序 web 热更新）
#
# 用法：
#   演练（只检查，不写任何文件）：
#     .\tools\release.ps1 -Check
#
#   发布（默认自动提交、推送并等待 GitHub Actions 打包完成）：
#     .\tools\release.ps1 -Summary "本次主题" -Changes "变更1","变更2"
#
#   只在本地发布，不推送：
#     .\tools\release.ps1 -Summary "本次主题" -Changes "变更1","变更2" -NoPush
#
#   工作区已手动把版本号改成目标版本：
#     .\tools\release.ps1 -SkipVersionBump
#
#   指定版本 / 用文件提供变更要点：
#     .\tools\release.ps1 -Version 4.0 -ChangesFile .\changes.txt
#
# 规则：
#   - 不带 -Version 时次版本号自动 +1（3.9 -> 3.10）
#   - 不带 -Changes 时自动取上一个 web-v* 标签以来的提交标题
#   - 本地归档用 git archive 生成，天然排除 data/ 等未跟踪文件
#   - 推送时优先使用本机代理 127.0.0.1:7890，代理未启动则直连
#   - 推送后默认用 gh 等待 release-web.yml 完成并校验 Release 附件
# ==============================================================================
param(
    [string]$Version,
    [string]$Summary,
    [string[]]$Changes,
    [string]$ChangesFile,
    [string]$ReadmeText,
    [string]$Date = (Get-Date -Format 'yyyy-MM-dd'),
    [string]$Repo = '',
    [string]$ArchiveDir = '',
    [string]$Proxy = 'http://127.0.0.1:7890',
    [switch]$SkipVersionBump,
    [switch]$NoPush,
    [switch]$NoWatch,
    [switch]$NoArchive,
    [switch]$SkipLint,
    [switch]$Check
)

$ErrorActionPreference = 'Stop'
$OutputEncoding = [System.Text.Encoding]::UTF8
try { [Console]::OutputEncoding = [System.Text.Encoding]::UTF8 } catch {}

if (-not $Repo) { $Repo = Split-Path $PSScriptRoot -Parent }
$Repo = [System.IO.Path]::GetFullPath($Repo)
if (-not $ArchiveDir) { $ArchiveDir = Join-Path (Split-Path $Repo -Parent) '报工系统-历史版本' }
$ArchiveDir = [System.IO.Path]::GetFullPath($ArchiveDir)

$editedFiles = New-Object System.Collections.Generic.List[string]

function Info([string]$Message) { Write-Host $Message }
function Step([string]$Message) { Write-Host ''; Write-Host "==> $Message" -ForegroundColor Cyan }
function Fail([string]$Message) { Write-Host "[失败] $Message" -ForegroundColor Red; exit 1 }

function Read-Utf8([string]$Path) {
    return [System.IO.File]::ReadAllText($Path, (New-Object System.Text.UTF8Encoding($false)))
}
function Write-Utf8([string]$Path, [string]$Text) {
    [System.IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}

function Invoke-Cmd([string]$Exe, [string[]]$CmdArgs) {
    # PowerShell 5.1 在 Stop 模式下会把原生命令的 stderr 当成异常，这里临时降级
    $previousEap = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $output = & $Exe @CmdArgs 2>&1
        $code = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previousEap
    }
    return @{ Code = $code; Output = (($output | Out-String).Trim()) }
}

function Invoke-CmdQuiet([string]$Exe, [string[]]$CmdArgs) {
    # 只取 stdout，丢弃 stderr，避免警告文本混进待解析的路径/JSON
    $previousEap = $ErrorActionPreference
    $ErrorActionPreference = 'SilentlyContinue'
    try {
        $output = & $Exe @CmdArgs 2>$null
        $code = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previousEap
    }
    $text = ''
    if ($null -ne $output) { $text = (($output | Out-String).Trim()) }
    return @{ Code = $code; Output = $text }
}

function Invoke-Git([string[]]$GitArgs) {
    $result = Invoke-Cmd 'git' (@('-C', $Repo) + $GitArgs)
    if ($result.Code -ne 0) {
        Fail ("git " + ($GitArgs -join ' ') + " 失败：`n" + $result.Output)
    }
    return $result.Output
}

function Test-Tcp([string]$HostName, [int]$Port, [int]$TimeoutMs) {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $client.BeginConnect($HostName, $Port, $null, $null)
        if (-not $iar.AsyncWaitHandle.WaitOne($TimeoutMs)) { return $false }
        $client.EndConnect($iar)
        return $true
    } catch {
        return $false
    } finally {
        $client.Close()
    }
}

# ---------------------------------------------------------------- 预检查
Step '检查仓库'
if (-not (Test-Path (Join-Path $Repo '.git'))) { Fail "不是 git 仓库：$Repo" }
$branch = (Invoke-CmdQuiet 'git' @('-C', $Repo, 'branch', '--show-current')).Output.Trim()
if ($branch -ne 'main') { Fail "当前分支为 $branch，发布必须在 main 分支" }
$gitUserName = (Invoke-CmdQuiet 'git' @('-C', $Repo, 'config', 'user.name')).Output
$gitUserEmail = (Invoke-CmdQuiet 'git' @('-C', $Repo, 'config', 'user.email')).Output
if (-not $gitUserName -or -not $gitUserEmail) {
    Fail '未配置 git 用户身份，请先执行：git config user.name "名字" / git config user.email "邮箱"'
}

$statusText = (Invoke-CmdQuiet 'git' @('-C', $Repo, 'status', '--porcelain')).Output
$pendingFiles = @()
if ($statusText) { $pendingFiles = @($statusText -split "`r?`n" | Where-Object { $_ }) }
Info "仓库：$Repo"
Info "分支：main"
if ($pendingFiles.Count -gt 0) {
    Info "待提交改动：$($pendingFiles.Count) 个（将一并纳入本次 release 提交）"
} else {
    Info '工作区干净'
}

$indexPath = Join-Path $Repo 'public\index.html'
$apiPath   = Join-Path $Repo 'public\api.php'
$authPath  = Join-Path $Repo 'public\actions\auth.php'
$logPath   = Join-Path $Repo 'docs\版本更新日志.md'
$readmePath = Join-Path $Repo 'README.md'
$handoverPath = Join-Path $Repo 'docs\AI开发交接-20261201.md'
foreach ($p in @($indexPath, $apiPath, $authPath, $logPath, $readmePath, $handoverPath)) {
    if (-not (Test-Path $p)) { Fail "缺少文件：$p" }
}

# ---------------------------------------------------------------- 版本号
Step '解析版本'
$authText = Read-Utf8 $authPath
if ($authText -notmatch "'version'\s*=>\s*'([0-9]+(?:\.[0-9]+)+)'") { Fail 'auth.php 未找到 bootstrap version' }
$currentVersion = $Matches[1]

$indexText = Read-Utf8 $indexPath
if ($indexText -notmatch '\?v=([0-9]+(?:\.[0-9]+)+)') { Fail 'index.html 未找到 ?v= 缓存号' }
$indexVersion = $Matches[1]
if ($indexVersion -ne $currentVersion) {
    Info "提示：index.html 缓存号 v$indexVersion 与 auth.php v$currentVersion 不一致，将统一为 v$currentVersion"
}

if ($SkipVersionBump) {
    $newVersion = $currentVersion
    if ($Version) {
        $requested = ($Version.Trim() -replace '^[vV]', '')
        if ($requested -ne $currentVersion) { Fail "-SkipVersionBump 时 -Version 必须等于当前版本 v$currentVersion" }
    }
    if ($indexVersion -ne $currentVersion) {
        Fail "跳过升版时 index.html（v$indexVersion）与 auth.php（v$currentVersion）必须一致"
    }
} elseif ($Version) {
    $newVersion = ($Version.Trim() -replace '^[vV]', '')
    if ($newVersion -notmatch '^\d+\.\d+$') { Fail '-Version 需形如 3.10（主版本.次版本）' }
} else {
    $verParts = $currentVersion.Split('.')
    $newVersion = "$([int]$verParts[0]).$(([int]$verParts[1]) + 1)"
}
if (-not $SkipVersionBump -and $newVersion -eq $currentVersion) { Fail "目标版本与当前版本相同：v$currentVersion" }
$tag = "web-v$newVersion"
$dateCompact = $Date -replace '-', ''
$archivePath = Join-Path $ArchiveDir "baogong-v$newVersion-$dateCompact.zip"

if (Invoke-Git @('tag', '--list', $tag)) { Fail "标签已存在：$tag" }
if (-not $NoArchive -and (Test-Path $archivePath)) { Fail "归档已存在：$archivePath" }

$lastTagResult = Invoke-CmdQuiet 'git' @('-C', $Repo, 'describe', '--tags', '--abbrev=0', '--match', 'web-v*', 'HEAD')
$lastTag = ''
if ($lastTagResult.Code -eq 0 -and $lastTagResult.Output) { $lastTag = $lastTagResult.Output.Trim() }

Info "当前版本：v$currentVersion"
Info "目标版本：v$newVersion"
Info "发布标签：$tag"
if ($lastTag) { Info "上一个发布：$lastTag" }

# ---------------------------------------------------------------- 变更要点
Step '整理变更要点'
$bullets = @()
if ($Changes) { $bullets += @($Changes) }
if ($ChangesFile) {
    if (-not (Test-Path $ChangesFile)) { Fail "变更要点文件不存在：$ChangesFile" }
    $bullets += @((Read-Utf8 $ChangesFile) -split "`r?`n" | Where-Object { $_.Trim() -and -not $_.Trim().StartsWith('#') })
}
if ($bullets.Count -eq 0 -and $lastTag) {
    $logResult = Invoke-CmdQuiet 'git' @('-C', $Repo, 'log', "$lastTag..HEAD", '--no-merges', '--pretty=format:%s')
    if ($logResult.Code -eq 0 -and $logResult.Output) {
        $bullets = @($logResult.Output -split "`r?`n" | Where-Object { $_ -and $_ -notmatch '^release:|^chore: 更新插件索引' })
    }
}
$bullets = @($bullets | ForEach-Object {
    $line = ($_ -replace '\s*[\r\n]+\s*', ' ').Trim()
    $line = $line -replace '^[-*]\s+', ''
    $line = $line -replace '^(feat|fix|chore|docs|refactor|perf|test|style|build|ci)(\([^)]*\))?[:：]\s*', ''
    $line.Trim()
} | Where-Object { $_ })

if (-not $Check -and $bullets.Count -eq 0) {
    Fail '没有变更要点：请用 -Changes 或 -ChangesFile 提供（也可先提交功能 commit 再发布）'
}
if (-not $Summary) {
    if ($bullets.Count -gt 0) {
        $Summary = ($bullets[0] -replace '^(feat|fix|chore|docs|refactor|perf|test)(\([^)]*\))?[:：]\s*', '')
    } else {
        $Summary = '常规更新'
    }
}
if (-not $ReadmeText) {
    if ($bullets.Count -gt 0) { $ReadmeText = "$Summary：" + ($bullets -join '；') } else { $ReadmeText = $Summary }
}
$ReadmeText = (($ReadmeText -replace '\s*[\r\n]+\s*', ' ').Trim()).Replace('|', '\|')

Info "主题：$Summary"
foreach ($b in $bullets) { Info "  - $b" }

# ---------------------------------------------------------------- 待检查文件
$changed = New-Object System.Collections.Generic.HashSet[string]
function Add-Changed([string[]]$Paths) {
    foreach ($p in $Paths) {
        if (-not $p) { continue }
        $line = $p.Trim()
        if (-not $line) { continue }
        # 过滤 PowerShell 错误格式化文本，只保留 git 输出的相对路径
        if ($line.StartsWith('+') -or $line.Contains(':') -or $line -match '^(所在位置|CategoryInfo|FullyQualifiedErrorId)') { continue }
        [void]$changed.Add(($line -replace '\\', '/'))
    }
}
Add-Changed @((Invoke-CmdQuiet 'git' @('-C', $Repo, '-c', 'core.quotePath=false', 'diff', '--name-only')).Output -split "`r?`n")
Add-Changed @((Invoke-CmdQuiet 'git' @('-C', $Repo, '-c', 'core.quotePath=false', 'diff', '--name-only', '--cached')).Output -split "`r?`n")
Add-Changed @((Invoke-CmdQuiet 'git' @('-C', $Repo, '-c', 'core.quotePath=false', 'ls-files', '--others', '--exclude-standard')).Output -split "`r?`n")
if ($lastTag) {
    Add-Changed @((Invoke-CmdQuiet 'git' @('-C', $Repo, '-c', 'core.quotePath=false', 'diff', '--name-only', "$lastTag..HEAD")).Output -split "`r?`n")
}
$changed = @($changed | Where-Object { $_ -and (Test-Path (Join-Path $Repo $_) -ErrorAction SilentlyContinue) })

function Invoke-Lint([string[]]$Files) {
    $phpFiles = @($Files | Where-Object { $_ -match '\.php$' -and $_ -notmatch '(^|/)vendor/' })
    $jsFiles  = @($Files | Where-Object { $_ -match '\.js$'  -and $_ -notmatch '(^|/)vendor/' })
    $phpCount = 0
    $jsCount = 0
    $jsSkipped = $false
    if ($phpFiles.Count -gt 0 -and -not (Get-Command php -ErrorAction SilentlyContinue)) { Fail '未找到 php，无法做语法检查' }
    foreach ($f in $phpFiles) {
        $r = Invoke-Cmd 'php' @('-l', (Join-Path $Repo $f))
        if ($r.Code -ne 0) { Fail "PHP 语法检查失败：$f`n$($r.Output)" }
        $phpCount++
    }
    if ($jsFiles.Count -gt 0) {
        if (Get-Command node -ErrorAction SilentlyContinue) {
            foreach ($f in $jsFiles) {
                $r = Invoke-Cmd 'node' @('--check', (Join-Path $Repo $f))
                if ($r.Code -ne 0) { Fail "JS 语法检查失败：$f`n$($r.Output)" }
                $jsCount++
            }
        } else {
            $jsSkipped = $true
            Info "  警告：未安装 node，跳过 $($jsFiles.Count) 个 JS 文件的语法检查"
        }
    }
    return @{ Php = $phpCount; Js = $jsCount; JsSkipped = $jsSkipped }
}

if (-not $SkipLint) {
    Step '语法检查（本次改动文件）'
    $lint = Invoke-Lint $changed
    Info "PHP：$($lint.Php) 个文件通过；JS：$($lint.Js) 个文件通过$(if ($lint.JsSkipped) { '（本机未安装 node，已跳过）' } else { '' })"
} else {
    $lint = @{ Php = 0; Js = 0; JsSkipped = $false }
    Step '语法检查（已跳过）'
}

# ---------------------------------------------------------------- 检查模式
if ($Check) {
    Step '检查模式（未写入任何文件）'
    Info "将修改：public/index.html、public/api.php、public/actions/auth.php"
    Info "将更新：docs/版本更新日志.md、README.md、docs/AI开发交接-20261201.md"
    if ($NoArchive) { Info '本地归档：跳过（-NoArchive）' } else { Info "本地归档：$archivePath" }
    Info "语法检查：PHP $($lint.Php) 个、JS $($lint.Js) 个$(if ($lint.JsSkipped) { '（node 未安装，JS 已跳过）' } else { '' })"
    Info '检查通过，去掉 -Check 即可正式发布'
    exit 0
}

# ---------------------------------------------------------------- 改版本号
Step "写入版本号 v$newVersion"
if ($SkipVersionBump) {
    Info '  已跳过版本号写入（-SkipVersionBump，使用工作区当前版本）'
    $apiTextCheck = Read-Utf8 $apiPath
    if ($apiTextCheck -notmatch [regex]::Escape("'$newVersion.0'")) {
        Fail "api.php 的 bg_app_version() 不是 $newVersion.0，无法跳过升版"
    }
} else {
    $t = Read-Utf8 $indexPath
    $oldQuery = "?v=$indexVersion"
    $queryCount = ([regex]::Matches($t, [regex]::Escape($oldQuery))).Count
    if ($queryCount -eq 0) { Fail "index.html 未找到 $oldQuery" }
    $t = $t.Replace($oldQuery, "?v=$newVersion")
    Write-Utf8 $indexPath $t
    [void]$editedFiles.Add('public/index.html')
    Info "  index.html：$queryCount 处缓存号 -> v$newVersion"

    $t = Read-Utf8 $apiPath
    $apiPattern = "(function\s+bg_app_version\s*\(\s*\)[\s\S]*?return\s+')[0-9]+(?:\.[0-9]+)*(';)"
    $tNew = [regex]::Replace($t, $apiPattern, ('${1}' + $newVersion + '.0${2}'))
    if ($tNew -eq $t) { Fail 'api.php 未找到 bg_app_version() 返回值' }
    Write-Utf8 $apiPath $tNew
    [void]$editedFiles.Add('public/api.php')
    Info "  api.php：bg_app_version() -> $newVersion.0"

    $t = Read-Utf8 $authPath
    $versionMatches = [regex]::Matches($t, "('version'\s*=>\s*')[^']+(')")
    if ($versionMatches.Count -ne 1) { Fail "auth.php 中 version 字段数量异常：$($versionMatches.Count)" }
    $replacement = "'version' => '" + $newVersion + "'"
    $t = $t.Substring(0, $versionMatches[0].Index) + $replacement + $t.Substring($versionMatches[0].Index + $versionMatches[0].Length)
    Write-Utf8 $authPath $t
    [void]$editedFiles.Add('public/actions/auth.php')
    Info "  auth.php：bootstrap version -> $newVersion"

    $editedFilesArray = @($editedFiles)
    if (-not $SkipLint -and $editedFilesArray.Count -gt 0) {
        Step '语法检查（版本号改动）'
        $lint2 = Invoke-Lint $editedFilesArray
        $lint.Php += $lint2.Php
        $lint.Js += $lint2.Js
        $lint.JsSkipped = $lint.JsSkipped -or $lint2.JsSkipped
    }
}

# ---------------------------------------------------------------- 更新文档
Step '更新文档'

# 版本更新日志：改「最新版本」并插入新段落
$t = Read-Utf8 $logPath
if ($t -match ("## v" + [regex]::Escape($newVersion) + "\s")) { Fail "版本日志已存在 v$newVersion 段落" }
$nl = "`n"
if ($t -match "`r`n") { $nl = "`r`n" }
$tNew = [regex]::Replace($t, '(?m)^> 最新版本：[^\r\n]*', "> 最新版本：**v$newVersion**（$Date）")
if ($tNew -eq $t) { Fail '版本日志未找到「最新版本」行' }
$t = $tNew
$anchorMatch = [regex]::Match($t, '(?m)^## v([0-9]+\.[0-9]+)')
if (-not $anchorMatch.Success) { Fail '版本日志未找到任何版本段落' }
$anchorIndex = $anchorMatch.Index
if ($SkipVersionBump) {
    $previousVersion = $anchorMatch.Groups[1].Value
} else {
    $previousVersion = $currentVersion
}

if ($SkipLint) {
    $verifyText = '发布脚本执行完成（-SkipLint 已跳过语法检查）。'
} elseif (($lint.Php + $lint.Js) -eq 0 -and -not $lint.JsSkipped) {
    $verifyText = '本次无 PHP/JS 代码改动，未运行语法检查。'
} else {
    $jsText = "``node --check`` 通过 $($lint.Js) 个改动 JS 文件"
    if ($lint.JsSkipped) { $jsText = 'JS 语法检查已跳过（本机未安装 node）' }
    $verifyText = "- ``php -l`` 通过 $($lint.Php) 个改动 PHP 文件；$jsText。"
}
$blockLines = @("## v$newVersion · $Date", '', "主题：$Summary", '', '### 变更', '')
foreach ($b in $bullets) { $blockLines += "- $b" }
$blockLines += "- 版本号升至 ``$newVersion``（静态资源缓存号、bootstrap ``version``、``bg_app_version()`` 三处一致）。"
$blockLines += @('', '### 验证', '', $verifyText, '', '---', '')
$block = ($blockLines -join $nl) + $nl
$t = $t.Substring(0, $anchorIndex) + $block + $t.Substring($anchorIndex)
Write-Utf8 $logPath $t
Info "  docs/版本更新日志.md：新增 v$newVersion"

# README 版本表：插新行 + 旧行归档路径
$t = Read-Utf8 $readmePath
$nl = "`n"
if ($t -match "`r`n") { $nl = "`r`n" }
$oldRowPattern = '(?m)^\|\s*v' + [regex]::Escape($previousVersion) + '\s*\|[^\r\n]*'
$oldMatch = [regex]::Match($t, $oldRowPattern)
if (-not $oldMatch.Success) { Fail "README 版本表未找到 v$previousVersion 行" }
$oldRow = $oldMatch.Value
$cellPattern = '\|\s*当前版本\s*\|\s*$'
if ($oldRow -notmatch $cellPattern) { Fail "README 的 v$previousVersion 行末不是「当前版本」，可能已归档" }

$archiveRel = ''
if (Test-Path $ArchiveDir) {
    $existingZip = Get-ChildItem -Path $ArchiveDir -Filter "baogong-v$previousVersion-*.zip" -File -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($existingZip) { $archiveRel = '报工系统-历史版本/' + $existingZip.Name }
}
if (-not $archiveRel) {
    $oldCells = $oldRow.Split('|')
    if ($oldCells.Count -ge 3 -and $oldCells[2].Trim() -match '^\d{4}-\d{2}-\d{2}$') {
        $archiveRel = "报工系统-历史版本/baogong-v$previousVersion-" + ($oldCells[2].Trim() -replace '-', '') + '.zip'
    } else {
        $archiveRel = "报工系统-历史版本/baogong-v$previousVersion-未知日期.zip"
    }
}
$oldRowNew = [regex]::Replace($oldRow, $cellPattern, ('| ' + $archiveRel + ' |'))
$newRow = "| v$newVersion | $Date | $ReadmeText | 当前版本 |"
$t = $t.Substring(0, $oldMatch.Index) + $newRow + $nl + $oldRowNew + $t.Substring($oldMatch.Index + $oldMatch.Length)
Write-Utf8 $readmePath $t
Info "  README.md：新增 v$newVersion，v$previousVersion 标记为 $archiveRel"

# 交接文档：版本与日期
$t = Read-Utf8 $handoverPath
$tNew = [regex]::Replace($t, '(?m)^> 更新日期：[^\r\n]*', "> 更新日期：$Date")
$tNew = [regex]::Replace($tNew, '(?m)^> 当前版本：[^\r\n]*', "> 当前版本：**v$newVersion**（$Date 发布）")
Write-Utf8 $handoverPath $tNew
Info "  docs/AI开发交接-20261201.md：更新版本信息"

# ---------------------------------------------------------------- 提交与标签
Step '提交并打标签'
Invoke-Git @('add', '-A') | Out-Null
$staged = (Invoke-CmdQuiet 'git' @('-C', $Repo, 'diff', '--cached', '--name-only')).Output
if (-not $staged) { Fail '没有可提交的改动' }
$commitMessage = "release: v$newVersion $Summary"
Invoke-Git @('commit', '-m', $commitMessage) | Out-Null
$commitHash = (Invoke-Git @('rev-parse', '--short', 'HEAD')).Trim()
Invoke-Git @('tag', '-a', $tag, '-m', "报工服务端 $tag") | Out-Null
Info "  提交：$commitHash $commitMessage"
Info "  标签：$tag"

# ---------------------------------------------------------------- 本地归档
$archiveInfo = ''
if ($NoArchive) {
    Info '本地归档：已跳过（-NoArchive）'
} else {
    Step '生成本地归档'
    if (-not (Test-Path $ArchiveDir)) { New-Item -ItemType Directory -Path $ArchiveDir | Out-Null }
    $archiveResult = Invoke-Cmd 'git' @('-C', $Repo, 'archive', '--format=zip', "--output=$archivePath", 'HEAD')
    if ($archiveResult.Code -ne 0) { Fail "本地归档失败：$($archiveResult.Output)" }
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $zip = [System.IO.Compression.ZipFile]::OpenRead($archivePath)
    try {
        $names = @($zip.Entries | ForEach-Object { $_.FullName })
        if ($names -notcontains 'public/index.html') { Fail '归档校验失败：缺少 public/index.html' }
        if (@($names | Where-Object { $_ -like 'data/*' }).Count -gt 0) { Fail '归档校验失败：包含 data/ 目录' }
        $entryCount = $zip.Entries.Count
    } finally {
        $zip.Dispose()
    }
    $sizeMb = [math]::Round((Get-Item $archivePath).Length / 1MB, 2)
    $archiveInfo = "$archivePath（$entryCount 个文件，$sizeMb MB）"
    Info "  $archiveInfo"
}

# ---------------------------------------------------------------- 推送与等待
$releaseUrl = "https://github.com/c1as/baogong-system/releases/tag/$tag"
if ($NoPush) {
    Step '本地发布完成（未推送）'
    Info "提交：$commitHash"
    Info "标签：$tag"
    if ($archiveInfo) { Info "归档：$archiveInfo" }
    Info '推送命令：'
    Info '  git push origin main'
    Info "  git push origin $tag"
    exit 0
}

Step '推送远端'
$proxyArgs = @()
if ($Proxy) {
    try {
        $proxyUri = [System.Uri]$Proxy
        if (Test-Tcp $proxyUri.Host $proxyUri.Port 400) {
            $proxyArgs = @('-c', "http.proxy=$Proxy")
            Info "使用代理：$Proxy"
        } else {
            Info '未检测到代理，直连推送'
        }
    } catch {
        Info '代理地址无效，直连推送'
    }
}

$pushResult = Invoke-Cmd 'git' (@('-C', $Repo) + $proxyArgs + @('push', 'origin', 'main'))
if ($pushResult.Code -ne 0 -and $proxyArgs.Count -gt 0) {
    Info '代理推送失败，尝试直连'
    $pushResult = Invoke-Cmd 'git' @('-C', $Repo, 'push', 'origin', 'main')
}
if ($pushResult.Code -ne 0) { Fail "推送 main 失败：`n$($pushResult.Output)" }
Info '  main 已推送'

$tagPushResult = Invoke-Cmd 'git' (@('-C', $Repo) + $proxyArgs + @('push', 'origin', $tag))
if ($tagPushResult.Code -ne 0 -and $proxyArgs.Count -gt 0) {
    $tagPushResult = Invoke-Cmd 'git' @('-C', $Repo, 'push', 'origin', $tag)
}
if ($tagPushResult.Code -ne 0) { Fail "推送标签失败：`n$($tagPushResult.Output)" }
Info "  $tag 已推送"

if ($NoWatch -or -not (Get-Command gh -ErrorAction SilentlyContinue)) {
    Step '发布完成'
    Info "Release：$releaseUrl"
    Info '未监听 CI：请稍后在 Actions 页确认 release-web.yml 成功'
    exit 0
}

$authCheck = Invoke-CmdQuiet 'gh' @('auth', 'status')
if ($authCheck.Code -ne 0) {
    Step '发布完成（gh 未登录，跳过 CI 监听）'
    Info "Release：$releaseUrl"
    exit 0
}

Step '等待 GitHub Actions 打包'
$deadline = (Get-Date).AddMinutes(10)
$run = $null
while ((Get-Date) -lt $deadline) {
    $listResult = Invoke-CmdQuiet 'gh' @('run', 'list', '--workflow=release-web.yml', '--limit', '20', '--json', 'databaseId,headBranch,status,conclusion,url')
    if ($listResult.Code -eq 0 -and $listResult.Output) {
        try {
            $runs = $listResult.Output | ConvertFrom-Json
            $run = @($runs | Where-Object { $_.headBranch -eq $tag }) | Select-Object -First 1
            if ($run -and $run.status -eq 'completed') { break }
        } catch {}
    }
    Start-Sleep -Seconds 8
}

if (-not $run) { Fail "10 分钟内未找到 $tag 的 CI 运行，请手动查看 https://github.com/c1as/baogong-system/actions/workflows/release-web.yml" }
if ($run.conclusion -ne 'success') { Fail "CI 运行未成功（$($run.conclusion)）：$($run.url)" }

$assetResult = Invoke-CmdQuiet 'gh' @('release', 'view', $tag, '--json', 'assets', '--jq', '.assets[].name')
$expectedAsset = "baogong-web-$tag.zip"
$hasAsset = $assetResult.Code -eq 0 -and $assetResult.Output -and ($assetResult.Output -split "`r?`n" -contains $expectedAsset)
if (-not $hasAsset) { Fail "CI 成功但 Release 未找到附件 $expectedAsset：$releaseUrl" }

Step '发布完成'
Info "版本：v$newVersion"
Info "提交：$commitHash"
Info "标签：$tag"
if ($archiveInfo) { Info "归档：$archiveInfo" }
Info "Release：$releaseUrl"
Info "附件：$expectedAsset"
