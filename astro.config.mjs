import { defineConfig } from 'astro/config';
import sitemap from '@astrojs/sitemap';

const SITE = 'https://milabuh.ru';

export default defineConfig({
  site: SITE,
  integrations: [sitemap({ filter: url => !url.endsWith('/politika-konfidencialnosti/') })],
  build: { inlineStylesheets: 'auto' },
  compressHTML: true,
});
