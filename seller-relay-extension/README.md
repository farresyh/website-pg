# PekanGame Seller Relay

Chrome extension that relays the seller optimizer's Digiflazz panel calls
through the founder's own Chrome (ADR-146, 2026-12-10 addendum). The server
decides everything; the extension only fetches the calls on `allowlist.json`
inside a pinned `member.digiflazz.com` tab and returns the answers. It never
solves a Cloudflare check.

## Set up (once per computer)

1. **Chrome profile.** In Chrome, add a profile named "PekanGame Bot". Use it
   only for this.
2. **Install.** In that profile open `chrome://extensions`, turn on
   **Developer mode**, click **Load unpacked** and pick this folder.
3. **Token.** On admin `/middleware/seller-optimizer` → Chrome Devices, add
   the computer (e.g. "Home PC") and copy the token. Open the extension's
   **Options** (Details → Extension options), paste it, Save.
4. **Log in.** The extension opens a pinned Digiflazz tab. Log in there
   (with the Google Authenticator code). Within a minute the admin page
   shows the Chrome as **Ready**.

## Waking the PC (Windows)

Runs are queued at 06:00, 19:00 and 23:00 MYT and wait up to 3 hours for a
ready Chrome.

1. Control Panel → Power Options → Change plan settings → Change advanced
   power settings → Sleep → **Allow wake timers: Enable**.
2. Task Scheduler → Create Task:
   - Triggers: daily at 05:55, 18:55 and 22:55.
   - Actions: start `chrome.exe` with arguments
     `--profile-directory="Profile N"` (the bot profile's folder; see
     `chrome://version` → Profile Path in that profile).
   - Conditions: tick **Wake the computer to run this task**.
3. Leave the PC asleep, not shut down.

## Mac

Keep the Mac awake and Chrome (the bot profile) open at the run times:
System Settings → Battery (or Energy) → **Prevent automatic sleeping when
the display is off** on power adapter. The extension keeps its panel tab
from being discarded by Memory Saver.

## When a run stops

Open the extension's options. `lastError` holds the last error the
extension hit, with its time; it is not overwritten by later polls.

## Updating

Replace this folder with the new one, then click **Reload** on the
extension in `chrome://extensions`. The admin page marks a Chrome whose
extension is older than the server expects as outdated.
