import { defineConfig } from 'astro/config';
import sitemap from '@astrojs/sitemap';

const SITE = 'https://milabuh.ru';

export default defineConfig({
  site: SITE,
  integrations: [sitemap({ filter: url => !['/politika-konfidencialnosti/', '/404/', '/404.html', '/404'].includes(new URL(url).pathname) })],
  build: { inlineStylesheets: 'auto' },
  compressHTML: true,
});
