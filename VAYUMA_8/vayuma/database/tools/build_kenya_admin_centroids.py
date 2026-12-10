#!/usr/bin/env python3
"""Build VAYUMA's Kenya ward/sub-county/county centroid catalogue for weather.

Open-Meteo forecasts are coordinate-based, so staff-onboarded locations must
resolve to coordinates as precisely as possible: ward centroid first, then
sub-county, then county. This tool joins ward centroids onto VAYUMA's official
IEBC catalogue (config/kenya_admin_units.php, built by
build_kenya_admin_units.py) and writes config/kenya_admin_centroids.php.

Centroid source: github.com/rmiyoyo/kenya-geo (data/wards.json) — ward names
from the original IEBC wards file, centroids computed from geoBoundaries
gbOpen KEN ADM3 polygons (public domain). 1,432 of 1,450 wards carry a
centroid there; the rest inherit their sub-county (constituency) average.

Usage:
    git clone --depth 1 https://github.com/rmiyoyo/kenya-geo /tmp/kenya-geo
    python3 database/tools/build_kenya_admin_centroids.py /tmp/kenya-geo/data

Writes:
    config/kenya_admin_centroids.php   (runtime lookup: ward/sub_county/county)
"""
import json
import os
import re
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))


def clean(name: str) -> str:
    """Mirror clean() in build_kenya_admin_units.py."""
    name = name.replace('\\', '/')
    name = re.sub(r'\s*/\s*', '/', name)
    name = re.sub(r'\s+-\s+', '-', name)
    name = re.sub(r'-Ini\b', '-ini', name)
    return re.sub(r'\s+', ' ', name).strip()


def key(name: str) -> str:
    """Tolerant lookup key; must match vayuma_admin_centroid_key() in PHP."""
    return re.sub(r'[^a-z0-9]', '', clean(name).lower())


def php_str(s: str) -> str:
    return "'" + s.replace('\\', '\\\\').replace("'", "\\'") + "'"


def _parse_php(s, i):
    """Recursive parser for the generated PHP subset: strings, [], '=>'."""
    assert s[i] == '['
    i += 1
    items, pairs, is_map = [], {}, False

    def skip(i):
        while i < len(s) and s[i] in ' \t\r\n':
            i += 1
        return i

    def string(i):
        assert s[i] == "'"
        j = i + 1
        buf = []
        while s[j] != "'":
            if s[j] == '\x00':
                buf.append("'")
                j += 1
            else:
                buf.append(s[j])
                j += 1
        return ''.join(buf), j + 1

    while True:
        i = skip(i)
        if s[i] == ']':
            return (pairs if is_map else items), i + 1
        if s[i] == "'":
            val, i = string(i)
        else:
            val, i = _parse_php(s, i)
        i = skip(i)
        if s[i] == ':':
            is_map = True
            i = skip(i + 1)
            if s[i] == '[':
                v2, i = _parse_php(s, i)
            else:
                v2, i = string(i)
            pairs[val] = v2
        else:
            items.append(val)
        i = skip(i)
        if s[i] == ',':
            i += 1
        elif s[i] == ']':
            return (pairs if is_map else items), i + 1


def load_units_tree():
    """Parse config/kenya_admin_units.php without PHP: flat quoted strings."""
    src = open(os.path.join(ROOT, 'config', 'kenya_admin_units.php'), encoding='utf-8').read()
    body = src[src.index('return ['):src.rindex(';')]
    body = body.replace("\\'", '\x00')  # protect PHP escaped quotes
    body = body.replace('=>', ':')
    data, _ = _parse_php(body, body.index('['))
    tree = {}  # county -> constituency -> [wards]
    for cname, cons in data.items():
        tree[cname] = {}
        for coname, wards in cons.items():
            tree[cname][coname] = list(wards)
    return tree


def main(data_dir: str) -> None:
    wards = json.load(open(os.path.join(data_dir, 'wards.json')))
    assert len(wards) == 1450, f'expected 1450 wards, got {len(wards)}'

    # Index dataset centroids by tolerant keys.
    by_con_ward = {}
    by_county_ward = {}
    for w in wards:
        c = w.get('centroid') or {}
        if 'lat' not in c or 'lng' not in c:
            continue
        lat, lon = round(float(c['lat']), 6), round(float(c['lng']), 6)
        if not (-5.0 <= lat <= 5.5 and 33.5 <= lon <= 42.0):
            continue  # outside Kenya bbox — geometry artefact
        ck = key(w['county_name'].replace(' County', ''))
        entry = (lat, lon)
        by_con_ward[(ck, key(w['constituency_name']), key(w['name']))] = entry
        by_county_ward.setdefault((ck, key(w['name'])), []).append(entry)

    tree = load_units_tree()
    ward_out, con_pts, county_pts = {}, {}, {}
    matched = missing = 0
    misses = []
    for cname, cons in tree.items():
        ck = key(cname)
        for coname, wnames in cons.items():
            ck2 = key(coname)
            pts = []
            for wname in wnames:
                k = f'{ck}|{ck2}|{key(wname)}'
                pt = by_con_ward.get((ck, ck2, key(wname)))
                if pt is None:
                    cands = by_county_ward.get((ck, key(wname)), [])
                    pt = cands[0] if len(cands) == 1 else None
                if pt is None:
                    missing += 1
                    misses.append(f'{cname}/{coname}/{wname}')
                    continue
                matched += 1
                ward_out[k] = pt
                pts.append(pt)
            if pts:
                con_pts[f'{ck}|{ck2}'] = (
                    round(sum(p[0] for p in pts) / len(pts), 6),
                    round(sum(p[1] for p in pts) / len(pts), 6),
                )
        cpts = [p for k, p in con_pts.items() if k.startswith(ck + '|')]
        if cpts:
            county_pts[ck] = (
                round(sum(p[0] for p in cpts) / len(cpts), 6),
                round(sum(p[1] for p in cpts) / len(cpts), 6),
            )

    out = os.path.join(ROOT, 'config', 'kenya_admin_centroids.php')
    with open(out, 'w', encoding='utf-8') as f:
        f.write('<?php\n')
        f.write('/**\n')
        f.write(' * Kenya ward/sub-county/county centroids for location-accurate weather.\n')
        f.write(' * GENERATED by database/tools/build_kenya_admin_centroids.py. Do not edit by hand.\n')
        f.write(' * Ward names: IEBC 2012 electoral units (config/kenya_admin_units.php).\n')
        f.write(' * Centroids: github.com/rmiyoyo/kenya-geo (geoBoundaries gbOpen KEN ADM3,\n')
        f.write(' * public domain). Keys: vayuma_admin_centroid_key() of the full path.\n')
        f.write(f' * Coverage: {matched} wards with own centroid, {missing} inherit sub-county average.\n')
        f.write(' */\n')
        f.write('return [\n')
        for level, data in (('ward', ward_out), ('sub_county', con_pts), ('county', county_pts)):
            f.write(f"  '{level}' => [\n")
            for k in sorted(data):
                lat, lon = data[k]
                f.write(f"    {php_str(k)} => [{lat}, {lon}],\n")
            f.write('  ],\n')
        f.write('];\n')
    print(f'wards matched: {matched}/1450 (own centroid), sub-counties: {len(con_pts)}/290, counties: {len(county_pts)}/47')
    if misses:
        print(f'inherit sub-county average ({len(misses)}): ' + '; '.join(misses[:20]) + (' …' if len(misses) > 20 else ''))


if __name__ == '__main__':
    main(sys.argv[1] if len(sys.argv) > 1 else '/tmp/kenya-geo/data')
