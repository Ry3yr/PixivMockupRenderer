#!/usr/bin/env python3
"""
Export Pixiv user artworks to CSV — parallel fetch, strict ID order, zero-drop.

Fields: imagename, id, publish_date, tags, likes, bookmarks, views, user_id, irl_filename

Usage:
    python pixiv_export.py --workers 4
    python pixiv_export.py --resume pixiv_75406576_XXXX.csv --workers 4
"""

import argparse
import csv
import os
import random
import sys
import time
from concurrent.futures import ThreadPoolExecutor, as_completed

import requests
from requests.adapters import HTTPAdapter
from urllib3.util.retry import Retry

HEADERS = {
    "User-Agent": (
        "Mozilla/5.0 (Windows NT 10.0; Win64; x64) "
        "AppleWebKit/537.36 (KHTML, like Gecko) "
        "Chrome/91.0.4472.124 Safari/537.36"
    ),
    "Referer": "https://www.pixiv.net/",
}

FIELDS = [
    "imagename",
    "id",
    "publish_date",
    "tags",
    "likes",
    "bookmarks",
    "views",
    "user_id",
    "irl_filename",
]


def make_session() -> requests.Session:
    s = requests.Session()
    s.headers.update(HEADERS)
    retry = Retry(
        total=8,
        connect=8,
        read=8,
        backoff_factor=1.0,
        status_forcelist=[429, 500, 502, 503, 504],
        allowed_methods=["GET"],
        respect_retry_after_header=True,
        raise_on_status=False,
    )
    adapter = HTTPAdapter(max_retries=retry, pool_connections=16, pool_maxsize=16)
    s.mount("https://", adapter)
    s.mount("http://", adapter)
    return s


def get_artwork_ids(session: requests.Session, user_id: str):
    url = f"https://www.pixiv.net/ajax/user/{user_id}/profile/all?useid={user_id}"
    attempt = 0
    while True:
        attempt += 1
        try:
            r = session.get(url, timeout=(10, 30))
            if r.status_code == 429:
                wait = min(60, 5 * attempt) + random.uniform(0, 2)
                print(f"[retry] list 429, waiting {wait:.1f}s", file=sys.stderr, flush=True)
                time.sleep(wait)
                continue
            r.raise_for_status()
            data = r.json()
            body = data.get("body") or {}
            ids = []
            for kind in ("illusts", "manga"):
                block = body.get(kind)
                if isinstance(block, dict):
                    ids.extend(block.keys())
            return ids or None
        except Exception as e:
            wait = min(60, 5 * attempt)
            print(f"[retry] list failed ({type(e).__name__}: {e}), waiting {wait}s",
                  file=sys.stderr, flush=True)
            time.sleep(wait)


def get_artwork_detail(session: requests.Session, art_id: str):
    url = f"https://www.pixiv.net/ajax/illust/{art_id}"
    attempt = 0
    while True:
        attempt += 1
        try:
            r = session.get(url, timeout=(10, 30))
            if r.status_code == 429:
                wait = min(60, 5 * attempt) + random.uniform(0, 2)
                print(f"[retry] {art_id} 429, waiting {wait:.1f}s (attempt {attempt})",
                      file=sys.stderr, flush=True)
                time.sleep(wait)
                continue
            if r.status_code in (403, 404):
                print(f"[warn] {art_id} permanent {r.status_code}", file=sys.stderr, flush=True)
                return None
            r.raise_for_status()
            data = r.json()
            body = data.get("body")
            if body is None:
                raise ValueError("empty body")
            return body
        except Exception as e:
            wait = min(30, 2 * attempt) + random.uniform(0, 1)
            print(f"[retry] {art_id} {type(e).__name__}: {e}, waiting {wait:.1f}s",
                  file=sys.stderr, flush=True)
            time.sleep(wait)


def build_row(body: dict, user_id: str, art_id: str):
    tags = []
    raw = body.get("tags")
    if isinstance(raw, dict):
        inner = raw.get("tags")
        raw = inner if isinstance(inner, list) else []
    elif not isinstance(raw, list):
        raw = []

    for t in raw:
        if isinstance(t, dict):
            tags.append(t.get("tag", "") or "")
        else:
            tags.append(str(t))

    return [
        body.get("title", "") or "",
        body.get("id", art_id),
        body.get("createDate", "") or "",
        "; ".join(tags),
        body.get("likeCount", 0),
        body.get("bookmarkCount", 0),
        body.get("viewCount", 0),
        body.get("userId", user_id),
        "",
    ]


def read_existing_ids(path: str):
    have = set()
    if not path or not os.path.isfile(path):
        return have
    with open(path, newline="", encoding="utf-8") as f:
        reader = csv.DictReader(f)
        if reader.fieldnames and "id" in reader.fieldnames:
            for row in reader:
                if row.get("id"):
                    have.add(str(row["id"]))
    return have


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--userid", default="75406576")
    ap.add_argument("--limit", type=int, default=None)
    ap.add_argument("--out", default=None)
    ap.add_argument("--workers", type=int, default=4)
    ap.add_argument("--resume", default=None)
    args = ap.parse_args()

    if not args.userid.isdigit():
        sys.exit("Invalid userid parameter. Must be numeric.")

    session = make_session()

    # 1) Fetch and lock in the ID list first (newest-first, numeric sort).
    raw_ids = get_artwork_ids(session, args.userid)
    if not raw_ids:
        sys.exit(f"No artworks found for user {args.userid}.")
    ids = sorted(raw_ids, key=int, reverse=True)
    if args.limit is not None:
        ids = ids[: args.limit]
    print(f"Found {len(ids)} artwork(s).", flush=True)

    have = read_existing_ids(args.resume) if args.resume else set()
    todo = [i for i in ids if i not in have]
    print(f"Have {len(have)}. Fetching {len(todo)} with {args.workers} workers...", flush=True)

    if args.resume:
        out_path = args.resume
        write_header = not os.path.isfile(out_path) or os.path.getsize(out_path) == 0
        mode = "a"
    else:
        out_path = args.out or f"pixiv_{args.userid}_{time.strftime('%Y%m%d_%H%M%S')}.csv"
        write_header = True
        mode = "w"

    f = open(out_path, mode, newline="", encoding="utf-8")
    w = csv.writer(f)
    if write_header:
        w.writerow(FIELDS)
        f.flush()

    results = {}
    done = 0
    skipped = 0
    total_todo = len(todo)

    # Emit rows strictly in sorted-ID order as soon as the prefix is ready.
    cursor = 0
    n_total = len(ids)

    def flush_ordered():
        nonlocal cursor
        while cursor < n_total:
            art_id = ids[cursor]
            if art_id in have:
                cursor += 1
                continue
            if cursor not in results:
                break
            body = results.pop(cursor)
            if body is not None:
                row = build_row(body, args.userid, art_id)
                w.writerow(row)
                f.flush()
                print(",".join(str(c) for c in row), flush=True)
            cursor += 1

    try:
        if todo:
            with ThreadPoolExecutor(max_workers=args.workers) as pool:
                futures = {
                    pool.submit(get_artwork_detail, session, ids[idx]): idx
                    for idx in range(n_total)
                    if ids[idx] not in have
                }
                for fut in as_completed(futures):
                    idx = futures[fut]
                    body = fut.result()
                    results[idx] = body
                    done += 1
                    if body is None:
                        skipped += 1
                    flush_ordered()
                    if done % 10 == 0 or done == total_todo:
                        print(f"  [{done}/{total_todo}] (skipped {skipped})", flush=True)
        f.flush()
    finally:
        f.close()

    print(f"Wrote {out_path} (fetched {done - skipped}, skipped {skipped})", flush=True)


if __name__ == "__main__":
    main()