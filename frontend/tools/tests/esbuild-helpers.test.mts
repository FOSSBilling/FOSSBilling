import assert from 'node:assert/strict';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, test } from 'node:test';

import { purgeCssFile } from '../esbuild-helpers.mts';

describe('purgeCssFile', () => {
  for (const area of ['admin', 'client'] as const) {
    test(`keeps classes used only in shared Twig partials in the ${area} theme`, async (t) => {
      const root = await mkdtemp(join(tmpdir(), 'fb-shared-'));
      t.after(() => rm(root, { recursive: true, force: true }));
      const themePath = join(root, area);
      const shared = join(root, 'shared', 'html');
      await mkdir(themePath);
      await mkdir(shared, { recursive: true });
      await writeFile(join(shared, 'logo.html.twig'), '<img class="hide-theme-dark"><img class="hide-theme-light">');
      const cssPath = join(themePath, 'theme.css');
      await writeFile(cssPath, '.hide-theme-dark,.hide-theme-light,.never-referenced{display:none}');

      await purgeCssFile(cssPath, { themePath, enabled: true, area });

      const purged = await readFile(cssPath, 'utf8');
      assert.match(purged, /\.hide-theme-dark/);
      assert.match(purged, /\.hide-theme-light/);
      assert.doesNotMatch(purged, /never-referenced/);
    });
  }

  test('keeps classes used only in html_custom overrides', async (t) => {
    const themePath = await mkdtemp(join(tmpdir(), 'fb-custom-'));
    t.after(() => rm(themePath, { recursive: true, force: true }));
    const customPath = join(themePath, 'html_custom');
    await mkdir(join(themePath, 'html'), { recursive: true });
    await mkdir(customPath, { recursive: true });
    await writeFile(join(customPath, 'layout.twig'), '<div class="custom-override"></div>');
    const cssPath = join(themePath, 'theme.css');
    await writeFile(cssPath, '.custom-override,.never-referenced{display:none}');

    await purgeCssFile(cssPath, { themePath, enabled: true, area: 'admin' });

    const purged = await readFile(cssPath, 'utf8');
    assert.match(purged, /\.custom-override/);
    assert.doesNotMatch(purged, /never-referenced/);
  });

  test('keeps rules for classes that only module templates use', async () => {
    const themePath = await mkdtemp(join(tmpdir(), 'fb-theme-'));
    await mkdir(join(themePath, 'html'), { recursive: true });
    await writeFile(join(themePath, 'html', 'layout.twig'), '<div class="page"></div>');

    const cssPath = join(themePath, 'vendor.css');
    await writeFile(
      cssPath,
      [
        '.page{margin:0}',
        '.tab-content>.tab-pane{display:none}',
        '.never-referenced{color:red}',
        '.fb-request-loader{animation:none}',
      ].join(''),
    );

    await purgeCssFile(cssPath, { themePath, enabled: true, area: 'client' });

    const purged = await readFile(cssPath, 'utf8');
    assert.match(purged, /\.page\{/);
    assert.match(purged, /\.tab-content>\.tab-pane/);
    assert.doesNotMatch(purged, /never-referenced/);
    assert.match(purged, /\.fb-request-loader/);
  });

  test('keeps runtime calendar attribute states with a theme-specific safelist', async () => {
    const themePath = await mkdtemp(join(tmpdir(), 'fb-calendar-'));
    await mkdir(join(themePath, 'html'), { recursive: true });
    await writeFile(join(themePath, 'html', 'layout.twig'), '<input class="datepicker">');
    const cssPath = join(themePath, 'vendor.css');
    await writeFile(cssPath, '[data-vc="calendar"][data-vc-calendar-hidden]{display:none}.unused{color:red}');

    await purgeCssFile(cssPath, {
      themePath,
      enabled: true,
      area: 'admin',
      additionalGreedySafelist: [/data-vc/],
    });

    const purged = await readFile(cssPath, 'utf8');
    assert.match(purged, /data-vc-calendar-hidden/);
    assert.doesNotMatch(purged, /\.unused/);
  });

  for (const area of ['client', 'admin'] as const) {
    test(`keeps PHP-generated avatar geometry and surfaces for ${area}`, async () => {
      const themePath = await mkdtemp(join(tmpdir(), 'fb-avatar-'));
      await mkdir(join(themePath, 'html'), { recursive: true });
      await writeFile(join(themePath, 'html', 'layout.twig'), "{{ avatar(profile.email) }}");
      const cssPath = join(themePath, 'theme.css');
      await writeFile(cssPath, '.db-avatar{flex-shrink:0;background-color:var(--tblr-secondary-bg)}.unused-avatar-example{color:red}');

      await purgeCssFile(cssPath, { themePath, enabled: true, area });

      const purged = await readFile(cssPath, 'utf8');
      assert.match(purged, /\.db-avatar\{/);
      assert.match(purged, /flex-shrink:0/);
      assert.doesNotMatch(purged, /unused-avatar-example/);
    });
  }

});
