# Welcome trailer drop-point

Put the finished film here and the floating `?` help launcher picks it up on the next
request — no code change, no version bump, no config:

```
vayuma-welcome-trailer.mp4          required name (or .webm)
vayuma-welcome-trailer-poster.jpg   optional 16:9 thumbnail
```

Resolution order used by `../../includes/help_trailer.php`:

1. `VAYUMA_TRAILER_URL` environment variable (HTTPS only) — use this instead of the
   file when the film is bigger than ~25 MB, or hosted on YouTube/Vimeo (watch URLs
   are converted to privacy-first embeds).
2. `vayuma-welcome-trailer.mp4` in this directory.
3. Neither → the help panel still opens, showing quick-start links, never an empty
   player.

Export: 1920×1080, H.264 + AAC, `+faststart` (seeking needs the index up front),
≤ 8 Mbps. The URL is content-fingerprinted by `includes/app_version.php`, so a
replaced file is fetched fresh by every browser and every service-worker cache.

Full recipe (generation, ffmpeg commands, commit steps, troubleshooting):
`VAYUMA_8/docs/VIDEO_TRAILER_HOWTO.md`. Creative brief for the generator:
`VAYUMA_8/docs/vayuma-welcome-trailer-prompt.md`.
