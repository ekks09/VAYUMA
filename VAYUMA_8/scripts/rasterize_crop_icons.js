#!/usr/bin/env node
/* VAYUMA community seed — rasterize the CC0 hedgerow crop icons (SVG) to
 * transparent 512px PNGs for the generated card art library (2026-12-12).
 * Usage: node scripts/rasterize_crop_icons.js   (requires: npm install sharp) */
'use strict';
const fs = require('fs');
const path = require('path');
const sharp = require('sharp');

const ROOT = path.dirname(path.dirname(path.resolve(__filename)));
const SRC = path.join(ROOT, 'storage', 'corpus', '_raw', 'hedgerow-garden_hedgerow-data', 'icons');
const OUT = path.join(ROOT, 'storage', 'corpus', 'icons_png');

(async () => {
  fs.mkdirSync(OUT, { recursive: true });
  const files = fs.readdirSync(SRC).filter((f) => f.endsWith('.svg'));
  let ok = 0;
  for (const f of files) {
    const svg = fs.readFileSync(path.join(SRC, f));
    try {
      await sharp(svg)
        .resize(512, 512, { fit: 'contain', background: { r: 0, g: 0, b: 0, alpha: 0 } })
        .png({ compressionLevel: 9 })
        .toFile(path.join(OUT, f.replace(/\.svg$/, '.png')));
      ok++;
    } catch (e) {
      console.error('skip', f, e.message);
    }
  }
  console.log(JSON.stringify({ icons: ok, out: OUT }));
})();
