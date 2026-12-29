#!/usr/bin/env bash
# Downloads product names once from Open Food Facts (open data, ODbL). Existing pages are kept.
mkdir -p "$(dirname "$0")/data/raw"; cd "$(dirname "$0")/data/raw" || exit 1
f="code,product_name,product_name_ar,product_name_en,brands,categories_tags"
get() { # country pages
  for p in $(seq 1 "$2"); do o="$1-$p.json"; [ -s "$o" ] && continue
    for _ in 1 2 3 4; do curl -s --compressed --max-time 240 -A 'osposleb-test/1.0' -o "$o.tmp" "https://world.openfoodfacts.org/api/v2/search?countries_tags_en=$1&fields=$f&page_size=100&page=$p&sort_by=unique_scans_n" && head -c1 "$o.tmp" | grep -q '{' && mv "$o.tmp" "$o" && break; sleep 15; done; sleep 7
    [ -s "$o" ] && echo "$o $(stat -c%s "$o") $(jq -c '[.count,(.products|length)]' "$o")"; done; }
# Visitors without an account may read ten pages of a list; the site asks for at most ten searches a minute.
get lebanon 10; get jordan 10; get egypt 10; get saudi-arabia 10; get united-arab-emirates 10
