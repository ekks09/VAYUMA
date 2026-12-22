# Getting the VAYUMA welcome trailer live

The in-app help button is **already built** (floating `?` launcher + video panel,
rendered by `includes/help_trailer.php` on every screen through the shared head).
Right now it shows quick-start links because there is no video yet. Add the file,
refresh, done — no code change, no deploy flag.

---

## 1. Where to save the video

```
VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4      ← required
VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer-poster.jpg  ← optional thumbnail
```

Exactly those names (the code probes `vayuma-welcome-trailer.mp4`, then `.webm`).
The poster must be `<videoname>-poster.jpg`.

```bash
# from the repo root, after you have the finished file
cp ~/Downloads/vayuma-trailer.mp4 VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4
git add VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4
git commit -m "feat(ux): welcome trailer for first-run members"
git push
```

Or on GitHub: repository → `VAYUMA_8/vayuma/assets/video/` → **Add file → Upload files**
→ commit. No Dockerfile change is needed — the image already copies
`VAYUMA_8/vayuma/`, and `includes/app_version.php` gives the file a content-hash URL,
so a replaced video reaches every browser immediately.

**Keep it ≤ ~25 MB in Git.** Beyond that, host it and point the app at it:

```
VAYUMA_TRAILER_URL = https://<your-bucket>.r2.cloudflarestorage.com/vayuma/trailer.mp4
                   | https://www.youtube.com/watch?v=<id>     (unlisted works)
                   | https://vimeo.com/<id>                   (player link auto-derived)
```

Set it in Render → your service → **Environment** (and it overrides the local file).
YouTube and Vimeo links are converted to privacy-first embeds automatically;
everything else must be HTTPS.

---

## 2. How to generate the video (do this today, no budget needed)

The full creative brief is in
[`vayuma-welcome-trailer-prompt.md`](./vayuma-welcome-trailer-prompt.md) —
§1 master prompt, §2 twelve-shot storyboard, §6 negative prompt.

### Route A — hybrid, fastest, best product accuracy (≈1–2 hours, free)

1. **Capture real screens** (this is what sells; AI models still garble UI text):
   ```bash
   # macOS: QuickTime / Cmd-Shift-5. Windows/Linux: OBS Studio (free).
   # Or straight from Chrome DevTools at 412×915 (phone viewport), record 60s:
   # welcome → register → OTP → role → farm setup → dashboard → a circle → Soko
   ```
2. **Generate b-roll** for shots 1, 2, 12 (hills, market, hands) in any
   text-to-video tool — Veo/Flow, Sora, Kling, Runway, Hailuo, Pika. Paste §1 once as
   the "style" prompt, then one storyboard row at a time. Two or three takes per shot.
3. **Voice-over**: paste §2's VO lines into ElevenLabs (or a free TTS), pick a calm
   Kenyan/East-African English voice, ~95 wpm.
4. **Music**: Pixabay / YouTube Audio Library → "afro-acoustic, kalimba, high-life
   guitar, no vocals, 100 bpm".
5. **Assemble** in CapCut or DaVinci Resolve (both free): screens in the middle,
   b-roll bookends, captions burned in (most viewers watch muted), end card.

### Route B — all-AI, 60 seconds (≈30–60 minutes)

Generate the 12 shots individually (never one long ask), same aspect ratio every
time, then concatenate with the `ffmpeg` commands below. Expect to redo the UI-heavy
shots — for those, Route A's real captures are strictly better.

### Export settings (both routes)

1920×1080 (or 1080×1920 for the in-app cut), 30 fps, H.264 High + AAC 160 kbps,
**faststart** so playback begins before the download finishes, ≤ 8 Mbps.

```bash
# normalise + compress one finished file, poster frame included
ffmpeg -i trailer-raw.mp4 -vf "scale=1920:1080:force_original_aspect_ratio=decrease,pad=1920:1080:(ow-iw)/2:(oh-ih)/2,fps=30" \
  -c:v libx264 -preset slow -crf 23 -pix_fmt yuv420p -movflags +faststart \
  -c:a aac -b:a 160k -ac 2 \
  VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4

ffmpeg -ss 6 -i VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4 \
  -frames:v 1 -q:v 3 VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer-poster.jpg

# if it is over ~25 MB, cut a 720p version (looks fine on phones)
ffmpeg -i VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4 \
  -vf scale=1280:-2 -c:v libx264 -crf 26 -preset slow -movflags +faststart \
  -c:a aac -b:a 128k /tmp/trailer-720.mp4

# stitch Route B's shots first, then run the normalise step above
printf "file '%s'\n" shot-01.mp4 shot-02.mp4 shot-03.mp4 > list.txt
ffmpeg -f concat -safe 0 -i list.txt -c copy trailer-raw.mp4
```

---

## 3. Check it works

Local (no server needed beyond your usual dev URL):

1. Put the file in `VAYUMA_8/vayuma/assets/video/`.
2. Reload any signed-in screen.
3. Bottom-**left**: a glass `?` tile with a small gold pulse dot. Click → panel opens
   with the film, four quick-start links, and **Hide help button**.
4. Force it directly: append `?help=trailer` to any page URL.
5. First-run behaviour: a new account on a clean device gets the panel once,
   ~1.8 s after load, and only if nothing is in flight; afterwards the flag
   `vayuma_help_trailer_seen` in `localStorage` keeps it quiet (the button stays).

Deployed: the file ships in the image; the URL is fingerprinted
(`?v=build-<sha>-<content-hash>`), so no cache-busting step is required.

---

## 4. Troubleshooting

| Symptom | Cause / fix |
| --- | --- |
| No video block, only links | The file isn't at that exact path/name, or `VAYUMA_TRAILER_URL` is not `https://` |
| Panel opens, video black | Poster missing and `preload="metadata"`: that's expected until the member taps play. Add `-poster.jpg` for a thumbnail |
| iOS won't start it automatically | By design — `playsinline` + a user tap. Autoplay would burn data on 3G |
| Stutters / seeks fail | Not `+faststart`. Re-run the ffmpeg command; Apache answers range requests (206) for static files, the file just needs its index up front |
| YouTube link shows nothing | Use a watch URL (`/watch?v=`), `/shorts/<id>` or `/embed/<id>`; the code converts it to `youtube-nocookie` |
| Button in the way on some screen | **Hide help button** in the panel footer sets `vayuma_help_button_hidden` per device |
| Wrong corner? | It is deliberately bottom-**left**: bottom-right is the AI assistant tile and the bottom centre is the toast stack + mobile dock |

---

## 5. Files that make it work

| Path | Role |
| --- | --- |
| `VAYUMA_8/vayuma/includes/help_trailer.php` | Video resolution (env → local file → none) and the launcher markup |
| `VAYUMA_8/vayuma/assets/css/help-trailer.css` | Glass tile, dock clearance, panel, reduced-motion |
| `VAYUMA_8/vayuma/assets/js/help-trailer.js` | Open/close, focus trap, Esc, seen flag, first-run, deep link |
| `VAYUMA_8/vayuma/includes/pwa.php` | Mounts it on every screen (`vayuma_help_head()`) |
| `VAYUMA_8/vayuma/assets/video/` | Where the mp4 lives |
| `VAYUMA_8/tests/help_trailer.test.cjs` | Pins geometry, a11y, resolution order and DOM behaviour |
| `VAYUMA_8/docs/vayuma-welcome-trailer-prompt.md` | The generator brief (storyboard, style, negatives, audio) |
