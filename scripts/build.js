'use strict';

// NOTE: Any npm package this script (or a package it calls, like esbuild)
// needs at build time must stay in package.json's "dependencies", not
// "devDependencies". Deploy runs `npm ci --omit=dev` before invoking this
// script (see scripts/server-hooks/post-receive, ADR-018), which deletes
// devDependencies entirely.
const esbuild = require('esbuild');
const fs = require('fs');
const { versatilesStyleOptions } = require('./versatiles-style-options.js');

const jsFiles = [
  'app/assets/js/api-client.js',
  'app/assets/js/statistics.js',
  'app/assets/js/location-picker.js',
  'app/assets/js/account-location-picker.js',
  'app/assets/js/car_details.js',
  'app/assets/js/imagedisplay.js',
  'app/assets/js/highlightDifferences.js',
  'app/assets/js/model-loader.js',
  'app/assets/js/car-showcase.js',
  'app/assets/js/car-list.js',
  'app/assets/js/factory-list.js',
  'app/assets/js/car-details-map.js',
  'app/assets/js/car-edit.js',
  'app/assets/js/contact-form.js',
  'app/assets/js/join-form-beacon.js',
  'app/assets/js/turnstile-reset.js',
  'app/admin/assets/admin-core.js',
  'app/admin/assets/backup-operations.js',
  'app/admin/assets/js/design-system.js',
  'app/admin/assets/js/tab-manage-cars.js',
  'app/admin/assets/js/tab-account-cleanup.js',
  'app/admin/assets/js/tab-owner-mgmt.js',
  'app/admin/assets/js/tab-verification.js',
  'app/admin/assets/js/load-owner-profile.js',
];

const cssFiles = [
  'app/assets/css/edit_car.css',
  'app/assets/css/location-picker.css',
  'app/assets/css/document-content.css',
  'app/admin/assets/admin-core.css',
];

const vendorFiles = [
  ['node_modules/filepond/dist/filepond.min.js', 'usersc/js/filepond.min.js'],
  ['node_modules/filepond/dist/filepond.min.css', 'usersc/css/filepond.min.css'],
  ['node_modules/filepond-plugin-image-exif-orientation/dist/filepond-plugin-image-exif-orientation.min.js', 'usersc/js/filepond-plugin-image-exif-orientation.min.js'],
  ['node_modules/filepond-plugin-file-validate-type/dist/filepond-plugin-file-validate-type.min.js', 'usersc/js/filepond-plugin-file-validate-type.min.js'],
  ['node_modules/filepond-plugin-file-validate-size/dist/filepond-plugin-file-validate-size.min.js', 'usersc/js/filepond-plugin-file-validate-size.min.js'],
  ['node_modules/filepond-plugin-image-preview/dist/filepond-plugin-image-preview.min.js', 'usersc/js/filepond-plugin-image-preview.min.js'],
  ['node_modules/filepond-plugin-image-preview/dist/filepond-plugin-image-preview.min.css', 'usersc/css/filepond-plugin-image-preview.min.css'],
  ['node_modules/filepond-plugin-image-resize/dist/filepond-plugin-image-resize.min.js', 'usersc/js/filepond-plugin-image-resize.min.js'],
  ['node_modules/filepond-plugin-image-transform/dist/filepond-plugin-image-transform.min.js', 'usersc/js/filepond-plugin-image-transform.min.js'],
];

/**
 * Builds the registry map style from a VersaTiles osm TileJSON.
 *
 * @param {string} base VersaTiles server origin.
 * @param {object} osmTileJson TileJSON for the osm source. Root-relative tile URLs are made absolute.
 * @returns {Promise<object>} The MapLibre style object.
 */
async function buildOsmStyle(base, osmTileJson) {
  const { osm } = await import('@versatiles/style');
  const tiles = osmTileJson.tiles.map((t) => (/^https?:\/\//.test(t) ? t : base + t));
  return osm(versatilesStyleOptions(base, { ...osmTileJson, tiles }));
}

/**
 * Prepares the MapLibre worker bundle for vendoring as a single .js file.
 *
 * Since 6.13.0 the worker is self-contained. A sibling file that it loads
 * would not be vendored, and the map would not load, so the build fails
 * instead. The check matches any quoted relative path and
 * any import.meta.url, not only "./<name>.mjs", because a later layout can use
 * hashed names, subdirectories or .js chunks.
 *
 * @param {string} workerSrc Contents of maplibre-gl-worker.mjs.
 * @returns {string} The worker source without its sourcemap comment.
 * @throws {Error} When the source references a relative path or import.meta.url.
 */
function vendorMaplibreWorker(workerSrc) {
  const chunks = [...new Set([
    ...[...workerSrc.matchAll(/["'`](\.{1,2}\/[^"'`\s]+)["'`]/g)].map(m => m[1]),
    ...(workerSrc.includes('import.meta.url') ? ['import.meta.url'] : []),
  ])].sort();
  if (chunks.length > 0) {
    throw new Error(
      `maplibre-gl-worker.mjs references relative path(s) or import.meta.url [${chunks.join(', ')}]. ` +
      'MapLibre changed its worker chunk layout. Update vendorMaplibreWorker() in ' +
      'scripts/build.js to vendor each chunk under a .js name (see git history for ' +
      'why .mjs breaks on some Apache servers).'
    );
  }
  // The comment points at a .mjs.map file that is not vendored, which would
  // 404 in browser devtools.
  return workerSrc.replace(/\n?\/\/# sourceMappingURL=.*\.mjs\.map\s*$/, '\n');
}

const build = () => Promise.resolve()
  // Check the worker before any file is written. The build runs in the live
  // deploy tree, so a failure after the new maplibre-gl.min.js is written
  // would serve it with the old worker, and the CDN caches that pair.
  .then(() => vendorMaplibreWorker(
    fs.readFileSync('node_modules/maplibre-gl/dist/maplibre-gl-worker.mjs', 'utf8')
  ))
  .then(vendoredWorker => Promise.all([
    ...jsFiles.map(f => esbuild.build({ entryPoints: [f], minify: true, outfile: f.replace(/\.js$/, '.min.js') })),
    ...cssFiles.map(f => esbuild.build({ entryPoints: [f], minify: true, outfile: f.replace(/\.css$/, '.min.css') })),
  ]).then(() => vendoredWorker))
  .then(async (vendoredWorker) => {
  console.log(`Built ${jsFiles.length + cssFiles.length} files.`);

  // usersc/js and usersc/css are gitignored build output (ADR-018) — they
  // won't exist on a fresh clone/checkout, so create them before writing.
  fs.mkdirSync('usersc/js', { recursive: true });
  fs.mkdirSync('usersc/css', { recursive: true });

  for (const [src, dest] of vendorFiles) {
    fs.copyFileSync(src, dest);
  }
  console.log(`Copied ${vendorFiles.length} vendor files.`);

  // Bundle MapLibre GL JS as a flat global (6.x ships ESM-only, no UMD
  // bundle) plus its co-located worker file and CSS.
  await esbuild.build({
    entryPoints: ['scripts/maplibre-entry.mjs'],
    bundle: true,
    format: 'iife',
    globalName: 'maplibregl',
    minify: true,
    outfile: 'usersc/js/maplibre-gl.min.js',
  });
  // .js (not .mjs) — some servers (e.g. Apache with no .mjs MIME
  // mapping, or serving .mjs with X-Content-Type-Options: nosniff and no
  // Content-Type) silently hang Chrome's `type: 'module'` Worker constructor
  // forever (map never renders, no console error).
  fs.writeFileSync('usersc/js/maplibre-gl-worker.js', vendoredWorker);
  // MapLibre 6.13.0 folded maplibre-gl-shared.mjs back into the worker. Builds
  // before that version wrote this file, and nothing loads it now.
  fs.rmSync('usersc/js/maplibre-gl-shared.js', { force: true });
  fs.copyFileSync('node_modules/maplibre-gl/dist/maplibre-gl.css', 'usersc/css/maplibre-gl.css');
  console.log('Copied MapLibre GL JS assets.');

  // Copy Chart.js self-hosted asset
  fs.copyFileSync('node_modules/chart.js/dist/chart.umd.min.js', 'usersc/js/chart.umd.min.js');
  console.log('Copied Chart.js asset.');

  // DataTables: each -bs5 package is a thin Bootstrap 5 styling wrapper —
  // the functional code lives in the corresponding non-bs5 core package.
  // Concatenate core + bs5 wrapper per extension (each is a self-contained
  // UMD IIFE, safe to concatenate) so app pages keep loading one script tag
  // per extension. Only Core, FixedHeader, and Responsive are used in app
  // JS (see ADR-011) — Buttons/ColVis are intentionally excluded.
  const concatFiles = (sources, dest) =>
    fs.writeFileSync(dest, sources.map(src => fs.readFileSync(src, 'utf8')).join(''));

  concatFiles(
    [
      'node_modules/datatables.net/js/dataTables.min.js',
      'node_modules/datatables.net-bs5/js/dataTables.bootstrap5.min.js',
    ],
    'usersc/js/datatables.min.js'
  );
  concatFiles(
    [
      'node_modules/datatables.net-fixedheader/js/dataTables.fixedHeader.min.js',
      'node_modules/datatables.net-fixedheader-bs5/js/fixedHeader.bootstrap5.min.js',
    ],
    'usersc/js/datatables-fixedheader.min.js'
  );
  concatFiles(
    [
      'node_modules/datatables.net-responsive/js/dataTables.responsive.min.js',
      'node_modules/datatables.net-responsive-bs5/js/responsive.bootstrap5.min.js',
    ],
    'usersc/js/datatables-responsive.min.js'
  );
  concatFiles(
    [
      'node_modules/datatables.net-bs5/css/dataTables.bootstrap5.min.css',
      'node_modules/datatables.net-fixedheader-bs5/css/fixedHeader.bootstrap5.min.css',
      'node_modules/datatables.net-responsive-bs5/css/responsive.bootstrap5.min.css',
    ],
    'usersc/css/datatables.min.css'
  );
  console.log('Vendored DataTables (core, fixedheader, responsive) assets.');

  // Generate VersaTiles style JSON. Since v6, osm({ theme: 'colorful' })
  // replaces colorful() — see node_modules/@versatiles/style/API_DESIGN.md,
  // "Migration from v5". tiles.versatiles.org retired the v5 "basics" sprite
  // sheet; the current sheet is /assets/sprites/base.{json,png} (the package
  // emits the extensionless ".../sprites/base" — MapLibre appends
  // .json/@2x.png itself).
  const VERSATILES_BASE = 'https://tiles.versatiles.org';
  // Passing urls.osm as a URL string makes osm() emit {type, url} — a live
  // reference to the TileJSON MapLibre fetches at map load. That TileJSON's
  // own "tiles" array is root-relative ("/tiles/osm/{z}/{x}/{y}"), which is
  // non-compliant with the TileJSON 3.0.0 spec (tile URLs must be absolute)
  // and which MapLibre (observed on 6.9.0; no fix listed through 6.10.0)
  // does not resolve against the TileJSON's own
  // origin — it resolves against the *page's* origin instead, so every tile
  // request 404s off the app's own domain. Work around it by fetching the
  // TileJSON ourselves and resolving "tiles" to absolute URLs
  // before handing it to osm(): this makes osm() inline the source instead
  // of referencing the TileJSON URL, matching v5's behavior of embedding an
  // already-absolute tile template directly in the generated style.
  //
  // Per ADR-018, this script runs synchronously on the production host on
  // every deploy, and a failed build correctly halts the deploy (see the
  // top-level .catch() below) — but a *hung* connection to this new
  // third-party dependency would stall an otherwise-unrelated deploy
  // indefinitely rather than fail fast. Bound it with a timeout so a slow
  // tiles.versatiles.org degrades to a loud build failure instead.
  const osmTileJson = await fetch(`${VERSATILES_BASE}/tiles/osm/tiles.json`, {
    signal: AbortSignal.timeout(10000),
  }).then((r) => r.json());
  const style = await buildOsmStyle(VERSATILES_BASE, osmTileJson);
  fs.writeFileSync('usersc/js/versatiles-colorful.json', JSON.stringify(style));
  console.log('Generated usersc/js/versatiles-colorful.json');
}).catch((err) => {
  console.error('Build failed:', err?.stack ?? err?.message ?? err);
  process.exit(1);
});

if (require.main === module) {
  build();
}

module.exports = { buildOsmStyle, vendorMaplibreWorker };
