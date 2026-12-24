// Run with node scripts/build-legal.mjs. The HTML is public even when Laravel is offline.
import { readFileSync, writeFileSync, mkdirSync, copyFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { join } from 'node:path';

const root = fileURLToPath(new URL('../', import.meta.url));
const dest = join(root, 'public/mkpos-plus');
mkdirSync(dest, { recursive: true });
const escape = value => value.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
const source = ['policies.md', 'other.md'].map(file =>
  readFileSync(join(root, 'resources/legal', file), 'utf8').replaceAll('\r', '').trim()
).join('\n\n');
const pages = source.split(/^# /m).filter(Boolean).map(entry => {
  const [intro, ...sections] = entry.trim().split(/^## /m);
  const [heading, summary] = intro.trim().split('\n');
  const [slug, title] = heading.split(' | ');
  if (!/^[a-z-]+$/.test(slug) || !title || !summary || !sections.length) throw Error(heading);
  return { slug, title: escape(title), summary: escape(summary), sections: sections.map(section => {
    const [name, ...copy] = section.trim().split('\n');
    return { name: escape(name), copy: copy.filter(Boolean).map(escape) };
  }) };
});
if (new Set(pages.map(page => page.slug)).size !== 9) throw Error('Expected nine policies');
const link = p => '<a href="' + p.slug + '.html">' + p.title + '</a>';
const support = `<footer id="support"><div class="wrap">
<div><h2>MKPOS Plus support</h2><p>K2softwarestudio · Thanlynn, Yangon, Myanmar</p>
<p>Developer · Moe Kaung</p><a href="mailto:shweyamin3454691@gmail.com">shweyamin3454691@gmail.com</a></div>
<div><h3>Phone &amp; Viber</h3><a href="tel:+959688683805">+95 9 688 683 805</a><a href="tel:+959682537158">+95 9 682 537 158</a><a href="tel:+959792104209">+95 9 792 104 209</a></div>
<div><h3>Get help</h3><a href="https://t.me/moekaungdev" rel="noreferrer">Telegram @moekaungdev</a>
<a href="mailto:shweyamin3454691@gmail.com?subject=MKPOS%20Plus%20account%20deletion">Request account deletion</a><a href="#top">Back to top ↑</a></div>
</div></footer>`;
function publish(slug, title, summary, body) {
  const html = `<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="description" content="${summary}">
<title>${title} · MKPOS Plus</title>
<link rel="icon" href="mkicon.png"><link rel="stylesheet" href="legal.css">
</head><body id="top">
<a class="skip" href="#content">Skip to content</a>
<header><div class="wrap"><a class="brand" href="https://www.mkposmyanmar.com/public/"><img src="mkicon.png" width="36" height="36" alt="">MKPOS Plus</a>
<nav aria-label="Main"><a href="index.html">All policies</a><a href="#support">Support</a></nav></div></header>
<main id="content" class="wrap"><div class="intro"><small>Version 1.0 · Updated 24 December 2026</small><h1>${title}</h1><p>${summary}</p></div>
${body}</main>${support}</body></html>\n`;
  writeFileSync(join(dest, slug + '.html'), html);
}
publish('index', 'Legal &amp; policies', 'How MKPOS Plus handles your data, payments and access across our apps and online shops.',
  '<nav class="grid" aria-label="Policies">' + pages.map((p, i) => `<a href="${p.slug}.html"><span>0${i+1}</span><h2>${p.title}</h2><p>${p.summary}</p></a>`).join('\n') + '</nav>');
for (const page of pages) {
  const toc = page.sections.map((s, i) => `<a href="#part-${i+1}">${s.name}</a>`).join('\n');
  const content = page.sections.map((s, i) => `<section id="part-${i+1}"><h2>${s.name}</h2>${s.copy.map(t => '<p>' + t + '</p>').join('\n')}</section>`).join('\n');
  const related = pages.filter(p => p !== page).map(link).join('\n');
  publish(page.slug, page.title, page.summary, `<div class="layout">
<nav class="toc" aria-label="On this page"><h3>On this page</h3>${toc}</nav>
<article>${content}<nav class="related" aria-label="Related policies"><h2>Other policies</h2>${related}</nav></article></div>`);
}
copyFileSync(join(root, 'public/landing/mkicon.png'), join(dest, 'mkicon.png'));
