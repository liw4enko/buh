import type { MarkdownInstance } from 'astro';
import { services } from './site';

type Guide = {
  service: string;
  checked: string;
  period?: number;
  archiveOf?: string;
  deadlines?: { who: string; date: string }[];
  title: string;
  h1: string;
  description: string;
  topic: string;
  lead: string;
  fact: string;
  detail?: string;
  prompt: string;
  button: string;
  faq: { q: string; a: string }[];
};

const files = import.meta.glob<MarkdownInstance<Guide>>('../articles/*.md', { eager: true });
function validDate(value: string) {
  return typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)
    && !Number.isNaN(Date.parse(value)) && new Date(value).toISOString().slice(0, 10) === value;
}

export function readableDate(iso: string) {
  return new Intl.DateTimeFormat('ru-RU', {
    day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC',
  }).format(new Date(iso)).replace(/\sг\.$/, '');
}

export const articles = Object.entries(files).map(([path, source]) => {
  const slug = path.split('/').pop()!.slice(0, -3);
  const page = source.frontmatter;
  const service = services.find(s => s.icon === page.service);
  if (!service) throw new Error('Неизвестная услуга в ' + path);
  if (!validDate(page.checked)) throw new Error('Проверьте дату проверки в ' + path);
  if (page.period !== undefined && (!Number.isInteger(page.period) || !page.title.includes(String(page.period)))) {
    throw new Error('Укажите отчётный год в period и title в ' + path);
  }
  for (const { who, date } of page.deadlines ?? []) {
    if (!who || !validDate(date) || !page.period || Number(date.slice(0, 4)) !== page.period + 1) {
      throw new Error('Проверьте срок годовой декларации в ' + path);
    }
  }
  return { slug, href: '/stati/' + slug + '/', page, service, source };
});

export const currentArticles = articles.filter(a => !a.page.archiveOf);
for (const { slug, page, source } of articles) {
  if (!page.archiveOf) continue;
  const current = currentArticles.find(a => a.slug === page.archiveOf);
  if (!current || current.page.service !== page.service || !page.period || !current.page.period
    || slug !== page.archiveOf + '-' + page.period || current.page.period <= page.period
    || source.compiledContent().trim() === current.source.compiledContent().trim()) {
    throw new Error('Архив ' + slug + ' требует отдельной, более новой редакции ' + page.archiveOf);
  }
}
