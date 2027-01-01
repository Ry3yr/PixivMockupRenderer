# Pixiv Gallery Renderer (Mockup)

A small self-hosted web tool that turns a CSV of Pixiv artwork metadata into a
fast, browsable gallery — with image previews, tag filtering, search, and live
stats refresh.

## What it is

The "Pixiv mockup" is a lightweight front-end (`index.html`) that reads a single
CSV file (`pixiv_matched.csv`) and renders each row as a gallery item:

- **Main artwork preview** — looks for the local image via `irl_filename`
  first, then falls back to `<id>.png|jpg|jpeg|webp|gif`.
- **Tags** — clickable, act as filters (e.g. `#ゆさあお`), with URL sync
  (`?tag=...`).
- **Search bar** — filter by artwork **ID** or **image name** (substring,
  case-insensitive), synced to `?q=...`.
- **Continuous horizontal strip** — 250×250 lazy-loaded thumbnails, sorted
  newest-first, drag/scroll to browse.
- **Stats display** — views / likes / bookmarks, pulled straight from the CSV.
- **Refresh stats button** — calls `updateartworkinfo.php` to fetch the latest
  Pixiv stats for the currently viewed artwork and update the CSV in place.

## Files

| File | Purpose |
|---|---|
| `index.html` | The gallery UI (pure HTML/CSS/JS, no build step). |
| `pixiv_matched.csv` | Artwork metadata: `imagename,id,publish_date,tags,likes,bookmarks,views,user_id,irl_filename`. |
| `updateartworkinfo.php` | Fetches fresh stats from Pixiv and updates the CSV **in place** (byte-level, monotonic, rate-limited). |
| `pixivinfofetch.php` | Imports artwork metadata from a Pixiv user/artwork link into the CSV. |
| `test.php` | Utility: lists folder contents + permissions, checks CSV presence. |


Working version 
[alcea-wisteria.de/artbackup/pixiv_render/](https://alcea-wisteria.de/artbackup/pixiv_render/)


## CSV format

```csv
imagename,id,publish_date,tags,likes,bookmarks,views,user_id,irl_filename
VrainsMas,153493072,2026-12-20T15:55:00+00:00,"遊戯王VRAINS; ゆさあお; 遊戯王男女CP; 杉咲美優; Christmas",0,0,20,115969453,2026-12-20-MerryVRAINSMAS.png 
