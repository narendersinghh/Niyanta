# Niyanta Tracker (desktop app)

The time tracker for Niyanta workspaces, for **Windows, macOS and Linux**. Since the web app no longer starts or stops time,
this app is how people track their day: Start (clock in), Pause, Resume and switch project without stopping. There is no
"end day": the day ends by itself at midnight (workspace time zone) and, if the person was tracking, continues in the new day on
the same project/task. Activity (active / idle) comes from keyboard and mouse input, and if the workspace turns it on, screenshots of
all screens are taken at the configured interval, with a small notice each time. Everything syncs with the server; the API
contract is in [`modules/Attendance/AGENT_API.md`](../modules/Attendance/AGENT_API.md).

Electron, plain JavaScript, no native modules. Activity comes from the system idle time (`powerMonitor.getSystemIdleTime()`,
read every second, the same on Windows, macOS and Linux): only whether there was keyboard or mouse input, nothing is counted
(no keystrokes, no mouse events) and there is no global input hook (versions 1.1.0 to 1.2.1 had one, `uiohook-napi`; it was
removed: Windows Defender treated it like a keylogger, and macOS needed the Accessibility permission for it).

```
src/main/      main.js (lifecycle, tray, window, tracking dot on the app icon, IPC, auto-launch, notifications, sync before
               quitting), tracker.js (state machine, activity slots, meeting mode, idle, heartbeats, screenshots, power
               events), activity.js (system idle time every second), meter.js (12-second activity blocks, grace,
               bridging, locked screen, wake-up, meeting slots), badge.js (tracking dot bitmaps), pomodoro.js (break reminder), api.js (HTTP client),
               queue.js (offline queue), capture.js (screenshots),
               toast.js (capture notice), store.js (config.json: prefs + encrypted token; state.json: caches; session.json: the running session), errors.js (error reporting),
               updater.js (update check, Update now, manual download), selfupdate.js (pure helpers: feed parsing,
               macOS helper script), guard.js (pure: IPC argument validation, link allowlist, rate limiter, safe file
               names, screenshot encryption, deep links, PKCE), connect.js (sign in with the browser)
src/preload/   contextIsolation bridge (window.tracker) and the notice window bridge
src/shared/    status.js (what the big counter shows; used by the window and the checks)
src/renderer/  index.html / app.js / styles.css (384 x 700 window, brand colours only), toast.html (capture notice)
build/         icon.png (1024, converted by electron-builder), icons/ (Linux), tray/ (tray states), mac entitlements
scripts/       icons.js (regenerate icons from the logo), check.js (syntax check + simulation + update checks + status-check.js:
               counter, meeting slots, sync before quitting, tracking dot, Windows activity and build), simulate.js
               (activity and pomodoro simulation on fake input timelines), updates-check.js (selfupdate.js checks, runs the
               generated macOS helper on fake bundles), tracker-check.js (no time accrues once the tracker is off),
               prefs-check.js (preferences survive restarts, new days, refreshes, sign-out and the 1.4.3 upgrade; the
               screenshot notice decision and window; the Windows build; start-up and memory budget), security-check.js
               (security regression checks, see Security),
               after-pack.js (afterPack: Electron fuses, then adhoc-sign.js: macOS signature with the project's own
               self-signed certificate, else ad hoc), after-sign.js (Windows: fills OriginalFilename), make-mac-cert.sh
               (creates that certificate once, see SIGNING.md)
```

## Develop

```bash
cd desktop
npm install
npm start                      # opens the app; sign in with your workspace URL, email and password
npm run check                  # node --check on every JS file, the simulation below and the update helper checks
npm run simulate               # activity % for typical input patterns (old vs new rule) and the pomodoro checks
NIYANTA_TRACKER_PROFILE=/tmp/tracker-2 npm start   # a second, separate profile (another user)
```

The activity source in use (and why the fallback is used) is written to `userData/logs/tracker.log`
(`activity source: keyboard and mouse input from the system idle time ...`).

`http://localhost` / `127.0.0.1` workspaces are allowed for development; any other address must be `https://`.

## Build installers

| Command | Output (in `dist/`) |
|---|---|
| `npm run dist:win` (on Windows) | `niyanta-tracker-<v>-win-x64.exe` (NSIS installer) + `.blockmap`, `latest.yml`; `niyanta-tracker-<v>-win-x64.msi` (MSI installer) and `niyanta-tracker-<v>-win-x64.zip` (portable) |
| `npm run dist:mac` (on macOS) | `niyanta-tracker-<v>-mac-x64.dmg` / `-arm64.dmg` and `.zip` + `.blockmap`, `latest-mac.yml` |
| `npm run dist:linux` (on Linux) | `niyanta-tracker-<v>-linux-x86_64.AppImage`, `niyanta-tracker-<v>-linux-amd64.deb`, `latest-linux.yml` |

The `latest*.yml` files are the auto-update metadata (version, file names, sha512, sizes). electron-builder writes them because
`build.publish` names a `generic` provider; its URL (`https://updates.invalid/...`) is a placeholder that the app replaces at
runtime with the workspace it is signed in to. Builds always run with `--publish never`; electron-builder uploads nothing.
Icons: `build/icon.png` is converted to `.ico` / `.icns` by electron-builder; run `npm run icons` (under `xvfb-run` on a
headless Linux box) after changing `src/renderer/logo.svg`.

### Windows: setup, MSI installer and portable zip

Some Windows 11 PCs quarantine the unsigned NSIS setup right after the download ("the file contains a virus or potentially
unwanted software"), in the browser and in PowerShell alike. Without a code-signing certificate the release therefore also
carries the same app (the same `Niyanta Tracker.exe`) in two other forms, offered on Time Tracking under *If Windows Security
blocks the setup*:

| File | What it is | How it updates |
|---|---|---|
| `...-win-x64.exe` | NSIS setup, per user (the main download) | electron-updater, one click (the only Windows file in `latest.yml`) |
| `...-win-x64.msi` | MSI (Windows Installer, WiX), per user by default, assisted UI (welcome, scope, install, *Run Niyanta Tracker* on the last page), desktop and Start menu shortcuts, fixed `upgradeCode` (`build.msi`) so a newer MSI replaces the installed one | **Update now** downloads the new `.msi` from the workspace, checks the sha512 the workspace recorded when it mirrored it (no checksum, no install), opens it with Windows Installer (`shell.openPath`: its normal window, no `msiexec` command line, nothing silent) and quits; the person clicks through it |
| `...-win-x64.zip` | Portable: extract anywhere and run `Niyanta Tracker.exe`, no installation | Not in place: the card says a new version is available and **Download the new version** opens the workspace's *Get the desktop app* page |

`scripts/dist-win.js` (`npm run dist:win`) builds the setup first (it must succeed), then the MSI and the zip from the very
same `dist/win-unpacked` (`--prepackaged`, no second pack). electron-builder writes Windows update info for NSIS only, so
`latest.yml` and NSIS auto-update are unchanged. A failed MSI / zip build is a warning (`NIYANTA_WIN_EXTRAS=required` makes
it fatal); the workflow step *Check the Windows MSI and portable zip* reads the MSI's product data and upgrade code and the
zip's file list, and removes a file that fails from the release rather than holding the setup back.

How the app knows which one it is (`selfupdate.windowsInstallKind`): `Uninstall Niyanta Tracker.exe` next to the exe means
the setup (it wins, so a setup install never loses electron-updater); `resources/niyanta-portable` means the zip (the file
exists only while `dist-win.js` builds the zip: the setup and the MSI never contain it, and the zip is the only target that
can be told apart this way, since all three are made from one packed folder); anything else is the MSI. `niyanta-tracker://`
is registered by the app itself at every start (`app.setAsDefaultProtocolClient`, the user's `HKCU\Software\Classes`), so
*Connect the desktop app* works for MSI and zip copies too. Install only one of the three: the MSI and the setup use the same
`%LOCALAPPDATA%\Programs\Niyanta Tracker` folder by default. Settings › *Uninstall* sends MSI copies to Windows Settings ›
Apps and tells zip users to delete the folder.

The NSIS compression is left at electron-builder's default (`normal`; the app is a 7z inside the setup). `store` would make
the setup about three times larger and `differentialPackage: false` would only make updates download the whole file; neither
is a known fix for Defender's verdict, so the MSI and the zip are the way around it, and the per-file submission below the
way to clear it.

### Releasing a new version

Releases live in the private repository `narendersinghh/Niyanta` (the same repository as the web app; web app releases use
tags `vX.Y.Z`, the tracker uses `tracker-vX.Y.Z`). Nothing is published publicly. A Niyanta server only needs the GitHub
access token in **Settings › Updates** (the same one app updates use, see docs/UPDATES.md).

1. Bump `version` in `desktop/package.json` (e.g. `1.2.0`) and commit: `git commit -am "Tracker 1.2.0"`.
2. Tag and push: `git tag tracker-v1.2.0 && git push origin main tracker-v1.2.0`.
3. `.github/workflows/desktop.yml` checks that the tag equals the `package.json` version (it fails otherwise), builds Windows,
   macOS and Linux, and creates the GitHub Release "Niyanta Tracker v1.2.0" (not a draft, not a prerelease) with all
   installers, `latest*.yml` and `.blockmap` files, using the workflow's own `GITHUB_TOKEN`.
4. Every Niyanta server with a GitHub token in **Settings › Updates** copies the release to `storage/desktop/1.2.0/` within
   30 minutes (Super Admins can press **Refresh now** there). From then on Time Tracking offers it and installed apps update.

Running the workflow by hand (Actions › Desktop tracker › Run workflow) makes test builds: workflow artifacts only, no release.

### Updates (in the app)

The app checks shortly after it starts, then every 5 hours, and 15 s after waking from sleep or unlocking (at most once per
15 minutes, so locking and unlocking often never adds checks; **Check for updates** in Settings is immediate): `GET /api/agent/version` (device
token). When the workspace has a newer version, the window pops up (without taking the focus) once per version with a prompt
**Niyanta Tracker 1.2.0 is available** (Later / **Update now**), and a prominent card stays at the top of the window (with up
to 4 lines of *what's new* when the `latest*.yml` has `releaseNotes`); the tray menu has the same item, and one OS
notification is shown per version. Nothing restarts without that click (or a normal quit, which installs a pre-downloaded update on
Windows / AppImage, as before). Clicking: progress bar, then tracking is paused (the click's time is sent; up to 15 s for the
server), the app installs and restarts, and on the next start tracking resumes by itself (`state.json` > `updateRestart`,
honoured within 30 minutes). The restart minutes are never counted and nothing is counted twice: if the pause did not reach
the server, the entry is closed at the click time first. If the version did not change after the restart, the card shows
the manual download instead.

All downloads come from `<workspace>/api/agent/updates/<file>` with the device token (the workspace mirrors the private
GitHub release; the app never talks to GitHub). Files an app downloads itself get no Mark-of-the-Web (Windows) and no
quarantine flag (macOS), so SmartScreen and Gatekeeper do not interfere.

| Install | What **Update now** does |
|---|---|
| Windows (NSIS) | electron-updater (generic provider). The update is pre-downloaded in the background; the click waits for it, then `quitAndInstall(true, true)`: silent NSIS update, app starts again. |
| Windows (MSI) | Downloads the new `.msi` (listed under `windows` by `/api/agent/version` with its sha512) to Downloads, checks it, pauses tracking, opens it with Windows Installer and quits. The installer's last page starts the new version; tracking resumes. |
| Windows (portable zip) | Nothing is installed: **Download the new version** opens the workspace's *Get the desktop app* page for the new zip. |
| Linux AppImage | electron-updater: the AppImage file is replaced in place and started again. |
| macOS, ad-hoc signed (no Developer ID) | Own updater (Squirrel.Mac refuses such apps): reads `latest-mac.yml`, downloads the zip for this Mac (arm64 on Apple silicon, also under Rosetta), checks its sha512, extracts it with `ditto -x -k` and starts a detached helper script (`selfupdate.macHelperScript`) that waits for the app to quit, swaps the bundle at its current path (from `process.execPath`; `/Applications`, or `~/Applications` when that is not writable, or when the app ran from the disk image / App Translocation), keeps the old copy until the new one is in place (restores it on failure), runs `xattr -cr` and opens the new version. Log: `userData/logs/update.log`. |
| macOS with a Developer ID | Detected at start (`codesign -dv` shows a TeamIdentifier): electron-updater / Squirrel.Mac as on Windows. `NIYANTA_MAC_UPDATER=custom` or `=squirrel` forces one or the other. |
| Linux .deb | Downloads the new .deb to Downloads and opens it with the system installer; the card shows `sudo apt install '<file>'` with Copy and a **Restart app** button (tracking resumes). |
| Anything failed, development build | **Download the new version**: saves the installer for this computer to Downloads (inside the app, no browser) and opens it, with 2-3 short steps (macOS: the dmg opens; quarantine is removed first; drag to Applications and Replace). |

Errors go to the workspace error log through the normal error reporting.

### First install (one-line commands on macOS and Linux, browser download on Windows)

Time Tracking › *Get the desktop app* shows a panel per OS (the visitor's OS first). macOS and Linux get a personal command
that downloads straight from the workspace (no quarantine flag) and checks the sha512 from the `latest*.yml`:

```bash
# macOS (zip for arm64/x64 -> /Applications or ~/Applications, xattr -cr, opens it) and Linux (AppImage -> ~/.local/bin + menu entry)
curl -fsSL "https://team.example.com/time/desktop/install.sh?k=<key>" | bash
```

Windows gets **Download for Windows** (a normal browser download; the page explains SmartScreen's *More info*, *Run
anyway*) and, under *Or use PowerShell*, a readable two-step command (nothing piped into `Invoke-Expression`, which
antivirus products flag as a download cradle):

```powershell
$f = "$env:USERPROFILE\Downloads\niyanta-tracker-<v>-win-x64.exe"; Invoke-WebRequest -Uri '<workspace>/time/desktop/get/<file>?k=<key>' -OutFile $f -UseBasicParsing; if ((Get-FileHash -Algorithm SHA512 -LiteralPath $f).Hash -eq '<sha512>') { Start-Process -FilePath $f } else { Write-Host 'The download is damaged. Run the command again.' }
```

The old `irm .../install.ps1?k=<key> | iex` route still answers for commands copied earlier. What still makes Windows warn
and what to do about it for free: [SIGNING.md](SIGNING.md).

The key is signed by the server for the signed-in user (HMAC with the app key, bound to this purpose and to the user's
session version), works for 2 hours, only for these routes and the installer files they fetch
(`/time/desktop/get/<file>?k=<key>`), is throttled and every script/download is audit-logged. Commands are only offered
on HTTPS workspaces (or localhost). Server side: `modules/Attendance/Services/DesktopInstall.php`.

### Code signing

**[SIGNING.md](SIGNING.md)** has the whole picture: the free macOS certificate that keeps Screen Recording through updates
(`scripts/make-mac-cert.sh`, secrets `MAC_SELF_CERT_P12`, `MAC_SELF_CERT_PASSWORD`), the per-release Microsoft Defender
submission for Windows, the Microsoft Store option, and what only a paid certificate fixes. Paid signing stays optional; the
workflow uses it only when its secrets exist:

| Platform | Secrets |
|---|---|
| Windows, Azure Trusted Signing | secrets `AZURE_TENANT_ID`, `AZURE_CLIENT_ID`, `AZURE_CLIENT_SECRET`; variables `AZURE_TRUSTED_SIGNING_ENDPOINT`, `AZURE_TRUSTED_SIGNING_ACCOUNT`, `AZURE_TRUSTED_SIGNING_PROFILE` (passed as `-c.win.azureSignOptions.*`) |
| Windows, OV/EV .pfx | `WIN_CSC_LINK` (base64 .pfx or https URL), `WIN_CSC_KEY_PASSWORD` |
| macOS | `MAC_CSC_LINK` (base64 Developer ID Application .p12), `MAC_CSC_KEY_PASSWORD`, and for notarisation `APPLE_ID`, `APPLE_APP_SPECIFIC_PASSWORD`, `APPLE_TEAM_ID` |

### Windows Defender

Some Windows devices deleted or quarantined the app. What the Windows build does, so heuristics have as little as possible
to object to (checked by `scripts/prefs-check.js`):

- **No scripts, shells or temporary executables.** *Settings › Uninstall* opens the app's own NSIS uninstaller visibly
  (`Uninstall Niyanta Tracker.exe --delete-app-data`, electron-builder's documented option; never `/S`). Up to 1.4.3 it wrote a `.cmd` file to
  `%TEMP%` and ran it in a hidden `cmd.exe` (waiting with `tasklist`, deleting folders and itself): the pattern of a dropper.
  No source file mentions `cmd.exe`, PowerShell, `.bat`/`.cmd`, `reg add`, `schtasks` or hidden consoles.
- **Conventional installer.** Per-user NSIS setup, `requestedExecutionLevel: asInvoker` (no administrator rights), version
  resource with product name, company (`author`), file description "Niyanta Tracker", copyright and trademark, a stable
  file name (`niyanta-tracker-<version>-win-x64.exe`). `build/installer.nsh` only writes the `niyanta-tracker://` key and,
  on a real uninstall, removes it and the update cache; it runs no programs.
- **Built-in mechanisms only.** Launch at startup: `app.setLoginItemSettings` (the user's Run key, switch in Settings).
  Updates: electron-updater, only after the person clicks *Update now* (no background download, no install on quit); it
  checks the sha512 and runs the new NSIS setup. MSI copies: the new `.msi` is checked and opened in its normal window.
- **Alternatives when the setup is quarantined:** the MSI installer and the portable zip (above). Defender judges each file
  on its own, so when the setup is flagged the MSI or the zip may still pass; each still needs its own false-positive
  submission when flagged (SIGNING.md).
- **Complete version resource.** `scripts/after-sign.js` fills `OriginalFilename` (electron-builder leaves it empty); the
  workflow fails a Windows build whose exe or setup lacks company, product, description, copyright or version. No input hook, no native module (activity comes from the system
  idle time), Electron fuses on (no `ELECTRON_RUN_AS_NODE`, no `--inspect`, asar integrity checked).
- **What remains** is inherent to a time tracker: starting with Windows, reading the idle time every second and, when the
  workspace enables it and the person consented, capturing the screen. On an **unsigned** app those are enough for some
  machine-learning detections. Free: a false-positive submission at https://www.microsoft.com/en-us/wdsi/filesubmission for
  each release (SIGNING.md has the checklist) and the browser download on Time Tracking instead of `irm | iex`. Paid: code
  signing (optional, above).

## Permissions per OS

- **macOS**: *Screen Recording* (System Settings › Privacy & Security › Screen Recording) is needed for screenshots; the app
  detects a missing permission and links to the right pane. Nothing else is asked (no Accessibility permission: activity
  comes from the system idle time). Launch at login uses Login Items.
- **Windows**: no special permission. Launch at login uses the Run registry key of the current user.
- **Linux**: works out of the box on X11. **Wayland**: the system idle time may read as 0 on some Wayland sessions; screen capture goes through the desktop portal and may ask every time (or be
  unavailable on some compositors). Launch at login writes
  `~/.config/autostart/niyanta-tracker.desktop`. Without a keychain service (gnome-keyring / kwallet) the device token is
  stored unencrypted in the user's profile (file mode 600). The capture notice uses a plain window on Linux (no transparency).

## The window

384 x 700, resizable between 360 x 600 and 460 x 900, never maximized or full screen. From the top: header (workspace, person,
settings), the update card when there is one, notices, the **status card** (state chip, a big counter: the session since the
last Start, Resume or project switch while tracking, with the day total in medium size below; while the tracker is off
(paused, on a break, not tracking, not started) the counter shows today's tracked time, frozen and dimmed, and never ticks;
the project / task), project and task pickers (choosing another one while tracking moves the timer to it at once), the main button (Start,
Pause or Resume), **Meeting mode**, today's summary (Total, Active, Activity %, Idle) and the sync line. Light and dark follow
the OS; only the Niyanta brand colours are used. Everything is reachable with the keyboard (dialogs keep the focus inside,
Escape closes them).

- **Meeting mode**: a switch under the main button. Time is tracked as usual (screenshots as configured; switching it on
  while not tracking starts or resumes tracking), idle detection and the automatic pause are off, and the slots it covers
  are sent with `meeting: 1`: kept and visible to managers, never counted in the activity average. It shows a countdown and
  turns off by itself after 30 minutes (the notice *Meeting mode turned off after 30 minutes* offers **Turn back on**), on
  Pause, or when switched off; the hint under the switch asks people to turn it off when the meeting is done.
- **Closing a notice**: every banner and card has a small **x** (*Dismiss*), sent through `tracker:dismiss` (ids allowlisted
  in `guard.DISMISS_IDS`). It closes that occurrence: a message for good, this break reminder (the next one after another
  full working period), this break countdown or *Break over*, this automatic pause, this offline spell, the Screen Recording
  and consent reminders until the next start (consent is still asked before any screenshot), and the update card for that
  version (`state.json` > `updateDismissed`; *Settings › Version* still offers it, a newer version shows again).
- **Status dot**: a steady dot on the taskbar / dock icon (no blinking): green while tracking, red while paused or not
  tracking, none when signed out. Windows taskbar overlay, macOS dock icon, Linux window icon (most taskbars other than
  GNOME show it; the tray icon shows the state everywhere).
- **Quitting with unsynced data**: Quit pauses tracking and then sends what is still in the offline queue. If that takes more
  than a moment the window shows "Syncing your data to the server. The app will close by itself when done." with progress
  and **Quit anyway**; after at most 60 s it quits, and anything left stays queued on disk for the next start. (Closing the
  window only hides it to the tray; tracking and syncing continue.)

## How it works

- **Sign-in**: `POST /api/agent/login` returns a personal device token, kept encrypted with the OS keychain (`safeStorage`).
  People see and disconnect devices on Time Tracking › Connected devices. Same lockout and rate limits as the web sign-in.
- **State machine**: the server is the source of truth; the app applies actions optimistically and sends them with their time
  (`at`). Retries never double-book (the server's actions are idempotent).
- **Offline**: actions, heartbeats (with idle spans), activity slots, screenshots and error reports go into a persisted queue
  (`userData/queue.json`, screenshots in `userData/pending/`) and are retried with exponential backoff. If the computer is
  offline for more than 10 minutes the server stops the entry at the last sync; the app tells the person and resumes when back.
  Queued heartbeats keep their time and are merged only while contiguous, so a gap is never counted.
- **Midnight**: the app checks the date (workspace time zone) every second and after waking up. Tracking at midnight: the
  server closes the running entry and the old day at 00:00 and continues on the same project/task in the new day (the app sends
  a heartbeat at once; no click needed). Asleep across midnight: the old entry ends at its last heartbeat and tracking resumes
  in the new day on waking. Paused at midnight: the old day ends; Start begins the new one.
- **Activity**: every second the app reads the system idle time (`powerMonitor.getSystemIdleTime()`: `GetLastInputInfo` on
  Windows, the IOHIDSystem idle time on macOS, X11 / logind on Linux), i.e. whether there was keyboard or mouse input; nothing
  is counted and nothing about what is typed is seen. Tracked time is measured in 12-second blocks (`src/main/meter.js`, all
  constants named there): a block is active when there was input in it or less than `GRACE_S` (1 s) before it began; a single
  inactive block between two busy blocks (input in `BUSY_S` = 4 different seconds) counts as active, so a short thinking pause
  in steady work is not lost while sparse input stays low; a locked screen or a sleeping computer is inactive at once (input
  then does not count, no grace or bridge across it) and the first block after waking is left out of the slot. Results
  (`npm run simulate`): steady typing 100%, focused work with short pauses about 95%, mixed work about 91%, reading with a
  scroll every 15-25 s about 68%, one input every 30 s about 43%, one input a minute about 21%, away 0%. Seconds are summed
  per **slot** = the screenshot interval (`screenshot_interval_seconds`, e.g. 180 s), counted from the workspace's midnight:
  activity % = active seconds / tracked seconds of the slot (paused time excluded). Every slot is sent to
  `/api/agent/activity` (also without screenshots or consent), and the screenshot taken at the end of the slot carries its
  activity % (the capture notice shows it). The open slot is saved with the session and continued after a quick restart
  (its next block is left out, like after waking).
- **Idle**: after `idle_minutes` without input the person is idle from the last input (the chip shows *Idle*); the timer keeps
  running and the idle time is saved automatically (heartbeat `idle_seconds` plus the span in `idle_spans`). Back before the
  maximum: the chip goes back to *Tracking*, nothing is asked. Idle until `idle_auto_pause_minutes` (default 15, from the last
  input): tracking pauses at last input + 15 min, so those 15 minutes are kept as idle time and nothing after is tracked. When
  the person is back, the window shows "Tracking paused after 15 min idle. Resume when you are back." with **Resume** (and a
  system notification when the window is not focused). Nothing is detected while paused; an idle span still open when tracking
  pauses (e.g. screen locked) ends at the pause.
- **Power**: locking the screen or sleeping pauses tracking (if the workspace setting is on) and unlocking / waking resumes it.
  Quitting the app while tracking pauses first; a system shutdown or log-out is delayed (Linux/macOS) until that is done.
- **Wrong computer clock**: times are sent on the server's clock (the offset comes from the `server_time` of its answers), so a
  computer that is minutes off tracks like any other; a clock set back while the app runs interrupts nothing.
- **Crash or power cut**: heartbeats (at most every 60 s) keep the running entry's end on the server, and the app saves locally
  every 15 s whether it is tracking and when it was last alive (`session.json`). On the next start after an unclean
  exit while tracking: back within 10 minutes (crash, quick restart) the entry is closed at the last alive moment and tracking
  resumes automatically with a note; after longer, the server closes the entry at its last heartbeat (at most a minute is lost,
  the time the computer was off is never counted) and the app shows the normal not-tracking state with a note, so nobody is
  tracked by surprise hours later (Resume, or Start in a new day). The server's stale job does the same if the app never returns.
- **Settings (gear icon)**: *Break reminder* › *Pomodoro break* (off by default; *Notify after working* 120 minutes, *Break
  length* 5 minutes; saved at once like every switch, the minutes as soon as they are valid): after that much tracked time without a break, pause or resume (idle time does not count; idle or sleep at
  least as long as the break resets it), a system notification and a banner say "Time for a 5-minute break" with **Take a
  break** (pauses and counts the break down, then "Break over" with **Resume**; tracking never resumes by itself) and
  **Snooze 10 min**. Pausing resets the counter. Stored only on this device (`config.json` > `pomodoro`), nothing is sent to
  the server and nothing ever resets it (see *Preferences that stick* below); notification buttons are on macOS, elsewhere the notification opens the window with the buttons.
  *Preferences*: **Screenshot alert** (the capture notice: off for everyone when the workspace turned the notice off; on
  and locked when the workspace does not let people turn it off; otherwise this computer's choice, on until turned off),
  **Launch at startup** (on by default; Login Items / Run key / `~/.config/autostart`) and **Message alert tone** (on by
  default: a short chime with the app's own messages, reminders and notifications, never with the screenshot notice).
- **Screenshots**: only with monitoring enabled, the person's consent (the app shows the notice and records consent via the
  API before the first capture) and while tracking. One capture at the end of each activity slot, all displays, max 1920 px
  wide, JPEG quality 60, uploaded with that slot's activity percentage (and the meeting flag). They are not shown in the app (only the small capture notice, if enabled); people see them on
  the web (My screenshots). The capture notice is a small window hidden 2.6 s after the capture (counted from the
  capture, so a slow load can never leave it on screen) and destroyed when no other capture follows within a minute, never focusable, click-through, placed inside the
  primary display's work area, excluded from screen capture where the OS allows it (Windows 10 2004+, macOS) and removed
  before the next capture.
- **Preferences that stick**: preferences and the sign-in live in `userData/config.json`; what changes all the time (the
  cached bootstrap, update bookkeeping; the 15-second session) in `userData/state.json` and `session.json`, so a busy file can
  never take a preference with it. Writes go through a `.tmp` file and a rename; when Windows refuses the rename (`EPERM`/`EBUSY` while a
  scanner or the indexer holds the file) it is retried and then written in place, and `config.json.bak` is read when
  `config.json` is found empty or damaged. Nothing resets a preference: not a new day, a bootstrap or state refresh, sign-out,
  an update (1.4.3's single `config.json` is migrated on the first start) or a crash. Up to 1.4.3 the pomodoro switch only
  took effect after **Save** and a refused rename on Windows was only logged, so the reminder came back after a restart.
- **Errors**: uncaught exceptions, unhandled rejections, failed syncs and capture failures are written to
  `userData/logs/tracker.log` and sent to the workspace error log (Audit log › Error logs, source *desktop*, with the version).
- **Updates**: see *Updates (in the app)* above.

## Tracker off: no time accrues

- **Pause, quit, shutdown, sleep, sign-out**: the pause carries the time it happened. On quit, system shutdown, sleep (auto
  pause on lock) and sign-out it is written to the offline queue on disk first and then sent, so a request cut off by the
  process ending or the system suspending is replayed with its real time on the next start. Tracking jobs (actions,
  heartbeats) are always sent before screenshots and activity, so a Pause never waits behind a failing upload.
- **Sleep without any power event** (lid closed, some Linux desktops): a tick gap of more than 30 s closes the entry where
  the sleep began (pause with that time) and tracking continues on waking, unless the screen is still locked (then it
  continues on unlock). After waking, idle counts from the wake-up.
- **Locked screen**: counts as no input even where the system idle time stays 0, so the idle auto-pause still happens.
- **Server**: an entry without heartbeats for 10 minutes is stopped at its last heartbeat on every read and never counted
  further (see `modules/Attendance/AGENT_API.md`, *Tracker off*), which also protects older apps.
- `scripts/tracker-check.js` (part of `npm run check`) replays each scenario with a fake clock.

## Resource use

The window is small and mostly static, so the app is built to do almost nothing between seconds:

- **Start-up** loads only what the window needs: the screenshot code, the capture notice, the taskbar dot and the uninstall
  helper are required on first use. Started at login (`--hidden`) the page loads inactive (`paintWhenInitiallyHidden: false`),
  so nothing ticks or paints until the window is opened. Spell checking is off and no Hunspell dictionary is downloaded.
- **One timer** in the main process (1 s: idle sample, slots, heartbeats every 60 s, state / bootstrap / update checks when
  due); the window's own clock runs only while it is visible and writes only the texts that changed. The status dot beats
  with the clock instead of an endless CSS animation (which kept the compositor drawing 60 frames a second).
- **Little IPC**: a hidden window gets no state at all (the latest is sent when it shows); the project list (up to thousands of
  tasks) is sent only when it changed; banners and the update card are re-rendered only when their HTML changes.
- **Disk**: `config.json` is written only when a preference changes; the 15-second session goes to its own small `session.json`.
- **Screenshots**: 1920 px max, JPEG 60; the notice thumbnail is a 160 px JPEG (about 5 KB) instead of a 240 px PNG; the
  notice window is dropped when no capture follows within a minute.
- Hardware acceleration stays on (with `--disable-gpu` Chromium still runs a GPU process for software compositing, and it
  saved nothing in measurements); background throttling stays at Electron's default (on).

Measured on Linux (packaged `dir` build, Xvfb, non-root user, mock workspace, 60 s windows after a 15 s settle, all
processes; 1.4.3 vs this version): CPU while tracking with the window open **6.5% to 1.1%** (renderer 3.9% to 0.7%, GPU
2.4% to 0.13%); hidden in the tray **1.1% to 0.2%**; time to a painted tracker about 0.4 s for both; memory (PSS, all
processes) about 290 to 310 MB for both, about 290 MB when hidden.

## Uninstall

Settings › **Uninstall Niyanta Tracker** (after a confirmation): tracking is paused and the offline queue is synced (at most
75 s), this device is signed out (token revoked on the server; token, keys and queue removed), the login item / autostart
entry and the `niyanta-tracker://` handler are removed, then the app quits and the removal runs. Windows: the installed
`Uninstall Niyanta Tracker.exe` is started directly with `--delete-app-data` (electron-builder's own option; visible, never
`/S`: it waits for or closes the app, removes the program, `%APPDATA%\Niyanta Tracker`, and `build/installer.nsh` the update
cache); no script or temporary file. An MSI copy is removed in Windows Settings › Apps (the app says so), a portable copy by
deleting its folder. macOS and Linux: a small `/bin/sh` helper (in a `ny-uninstall-*` temp folder, every path checked by
`guard.uninstallPath`) waits for the app to quit and removes the `.app` (only from /Applications or ~/Applications), data,
logs, caches and saved state; an AppImage with its `.desktop` entries and data; for a `.deb` install the data, and the app
shows `sudo apt remove niyanta-tracker`. The helper logs each step and deletes its folder at the end; if something is left it
keeps the log and says so (dialog on macOS, notification on Linux). Not available in a development run.

## Sign in with your browser

The sign-in screen's main button is **Sign in with your browser**; nobody has to type the workspace address or a password.

- **From the website** (download page, *Connect the desktop app*, or the install script): the browser opens
  `niyanta-tracker://connect?ws=<workspace>&code=<one-time code>`. The app asks *Connect to <host> as the person signed in
  on that website?* the first time it sees that host (and always when it would switch from another workspace), then trades
  the code at `POST <ws>/api/agent/connect {code, device_name, device_os, app_version}` for a device token (same answer as
  `/api/agent/login`). Already signed in to that workspace: the window comes up with *Already connected*.
- **From the app**: with the stored workspace (or the address typed after *Change*) the app opens
  `<ws>time/desktop/connect?challenge=&state=&device=&os=` and shows *Waiting for your browser... Cancel*. The link that
  comes back must carry the same state; the code is traded together with the PKCE verifier. Errors (`code_invalid`,
  `code_expired`, `verifier_mismatch`, `disabled`, ...) show a short message and *Try again*.
- *Use email and password instead* keeps the old form.
- The device token does not depend on the website session: signing out of the website leaves the app signed in. The app
  signs out only on *Sign out*, a `401` (token revoked or expired, account deactivated) or a `403` `disabled` / `forbidden`.
- The scheme is registered by the installers (`package.json` `build.protocols`: macOS `CFBundleURLTypes`, the Linux
  `.desktop` `MimeType=x-scheme-handler/niyanta-tracker`; `build/installer.nsh`: `HKCU\Software\Classes\niyanta-tracker`
  on Windows) and by the app at every start (`app.setAsDefaultProtocolClient`, development runs with the app path; an
  AppImage writes `~/.local/share/applications/niyanta-tracker-url.desktop` and sets it with `xdg-mime`).
- Try it: macOS `open "niyanta-tracker://connect?ws=https%3A%2F%2Fteam.example.com%2F&code=<code>"`; Windows
  `start "" "niyanta-tracker://connect?ws=...&code=..."` (or `reg query HKCU\Software\Classes\niyanta-tracker\shell\open\command`);
  Linux `xdg-open "niyanta-tracker://connect?..."` (`xdg-mime query default x-scheme-handler/niyanta-tracker`).

## Security

What the app does to keep the device token, the screenshots and the computer safe; `npm run check` runs
`scripts/security-check.js`, which fails when any of this regresses (window flags, CSP, IPC validation, HTTPS and redirect
policy, storage, fuses, package contents).

- **Process and windows**: `app.enableSandbox()`; every window has `contextIsolation`, `sandbox`, `nodeIntegration: false`,
  `webviewTag: false`, `webSecurity`, no plugins or experimental features, devtools only in development. The pages are the
  two bundled files (`file://` inside `src/renderer`): navigation anywhere else, redirects, `window.open`, `<webview>` and page
  downloads are refused for every web contents; every permission request (camera, notifications, clipboard read, devices...)
  is denied (screenshots are taken by the main process with `desktopCapturer`). Certificate errors are never accepted. The
  only custom protocol is the OS-level `niyanta-tracker://` scheme for sign-in links (see below); no scheme is registered
  inside the app (`protocol.handle`). `ELECTRON_RUN_AS_NODE` and `NODE_OPTIONS` are removed from the environment at start.
- **Fuses** (`scripts/after-pack.js`, `@electron/fuses`): in every installer `runAsNode` is off (the binary cannot be used as
  a Node runtime), `NODE_OPTIONS` and `--inspect` are ignored, cookie encryption is on, the app loads only from `app.asar`,
  and on macOS and Windows the asar is validated against the hash electron-builder embeds (a modified `app.asar` does not
  start). The fuses are flipped before the ad-hoc signature, so the macOS signature stays valid.
- **Pages**: strict Content-Security-Policy (`default-src 'none'`, scripts and styles only from the app, no inline scripts,
  `connect-src 'none'`), no inline event handlers, every server string is HTML-escaped (`esc`) before it is rendered.
- **IPC**: the preload exposes a fixed set of typed functions (`window.tracker`), never `ipcRenderer`. Each handler checks that
  the call comes from the main frame of the app's own window, validates every argument (types, allowlists, id ranges, string
  lengths: `src/main/guard.js`) and is rate limited per channel (renderer error reports 10/min, sign-in 10/min). Links leave
  the app through one function: only http(s) URLs on the signed-in workspace (or niyanta.app) reach `shell.openExternal`;
  the macOS Screen Recording pane is a constant.
- **Network**: workspace addresses must be `https://` (http only for localhost development); other schemes and addresses
  with credentials are refused. Requests use Electron's network stack (`net.request`, system proxy and certificate store)
  with manual redirect handling: a redirect is followed only within the workspace's origin, so the device token never
  travels to another site; responses are capped (4 MB JSON, 1 MB update feed, 600 MB installer) and every request has a
  timeout (downloads also a 60 s stall limit). Retries use exponential backoff with jitter (3 s doubling to 5 minutes) and
  the periodic state refresh backs off the same way while offline. `electron-updater` 6.8.11 or newer (fixes the
  cross-origin credential leak of older versions), no downgrades or prereleases; everything it and the macOS updater
  download is verified against the sha512 in `latest*.yml` before it is installed; manual installers are verified when the
  server offers a checksum (`/api/agent/version` `files[].sha512`, else the feed). File names from the server are checked
  (`guard.safeFileName`) before they are joined to a folder.
- **Data at rest** (`userData`, file mode 600, folders 700): the device token and the screenshot key are encrypted with the
  OS keychain (`safeStorage`); screenshots waiting in the offline queue are AES-256-GCM encrypted files (`pending/*.enc`,
  a random key per installation), deleted right after the upload, bounded to 400 files / 120 MB / 24 hours (oldest first),
  and files no queued job refers to are deleted at start. Nothing is captured while the screen is locked or the computer
  asleep. Sign-out deletes the token, the key, the queue, the cached bootstrap and the saved session. Logs rotate at 2 MB
  (two backups) and bearer tokens / password fields are scrubbed from every line before it is written or sent.
- **Sign in with your browser** (`src/main/connect.js`, `guard.parseDeepLink`): a `niyanta-tracker://connect` link is
  parsed strictly (scheme, host `connect`, no credentials or port, `ws` https or http only for localhost, no credentials in
  it, code 20 to 128 of `[A-Za-z0-9_-]`, state 16 to 64 of `[A-Za-z0-9._~-]`, each once, at most 2048 characters) and
  links are limited to 20 a minute. A link the app did not start asks before it does anything (first time a host is seen,
  always when it would switch workspace); a link for the workspace already signed in trades nothing. The app's own
  sign-in uses PKCE S256 (32-byte verifier) and a 24-byte state, compared in constant time, valid 10 minutes, used once,
  kept sealed with the OS keychain; links with another state are ignored. The code is traded on a separate client with
  no token, so a failed attempt never touches the current session. The connect page opens in the browser only on the
  workspace's own host.
- **Quitting**: the sync before quitting is bounded (at most 60 s, Quit anyway at any time) and a hard ceiling of 75 s
  guarantees the app exits even if a request hangs. A crashed page is reloaded (at most 3 times in 5 minutes).
- **Package**: one runtime dependency (`electron-updater`, `npm audit --omit=dev` is clean); the installer contains `src/`
  and `package.json` only (no scripts, tests or docs), nothing is unpacked from the asar, Windows asks for no elevation.
  What `npm audit` still lists is in the build toolchain only (`electron-builder` 25 › `node-gyp` › `tar`), which never runs
  on an installed app and never extracts untrusted archives here (no native modules).
- **Verify on a real machine**: `npm run dist`, then `NIYANTA_CHECK_DIST=1 npm run check` reads the fuse wire of
  `dist/*-unpacked`; on macOS `codesign -dv --verbose=2 "dist/mac-arm64/Niyanta Tracker.app"` must show a valid signature
  after the fuses; `ELECTRON_RUN_AS_NODE=1 <binary> -e "console.log(1)"` must start the app, not print 1; the `pending/`
  folder must hold only `.enc` files while offline.

## Privacy

The app records: start/pause times, the chosen project/task, active and idle seconds, and per slot how much of it had keyboard or mouse input (whether there was input,
never what is typed, no counts, no mouse positions, no URLs or window titles), and, only when the workspace enables monitoring and the person accepted
the notice, screenshots while tracking. People can see all of it in the web app (Time Tracking, Timesheets, My screenshots),
revoke screenshot consent at any time, and screenshots are deleted after the workspace's retention period.
