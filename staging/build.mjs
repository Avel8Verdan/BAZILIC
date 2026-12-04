import { copyFile, mkdir, readFile, readdir, writeFile } from 'node:fs/promises';
import { join } from 'node:path';

export async function prepareStaging(root, output) {
  await Promise.all(['staging', 'api'].map((directory) => mkdir(join(output, directory))));
  await Promise.all(['theme.css', 'theme.js', 'concept.js', 'lead.js'].map((file) => (
    copyFile(join(root, 'staging', file), join(output, 'staging', file))
  )));
  await Promise.all(['booking.php', 'leads.php'].map((file) => (
    copyFile(join(root, 'staging/server', file), join(output, 'api', file))
  )));
  await copyFile(join(root, 'telegram-bot', 'site-preview-asset.php'), join(output, 'site-preview-asset.php'));

  const additions = [
    '<meta name="robots" content="noindex, nofollow">',
    '<link rel="stylesheet" href="/staging/theme.css">',
    '<script type="module" src="/staging/concept.js"></script>',
  ];
  for (const page of await readdir(output, { recursive: true })) {
    if (!page.endsWith('.html')) continue;
    const file = join(output, page);
    const html = (await readFile(file, 'utf8')).replace(/\s*<script type="module" src="\/booking-submit\.js"><\/script>/, '');
    const scripts = page === 'index.html' ? ['<script type="module" src="/staging/lead.js"></script>'] : [];
    const withTheme = html.replace(/<meta name="robots"[^>]*>\s*/, '').replace(/(<link rel="stylesheet" href="\/styles\.css")/,
      '<script src="/staging/theme.js"></script>\n  $1');
    await writeFile(file, withTheme.replace('</head>', `  ${[...additions, ...scripts].join('\n  ')}\n</head>`));
  }

  const config = join(output, '.htaccess');
  const apache = (await readFile(config, 'utf8')).replace(/\bconnect-src [^;]+;/, "connect-src 'self';");
  await Promise.all([
    writeFile(config, apache.replace('<IfModule mod_headers.c>', '<IfModule mod_headers.c>\n  Header always set X-Robots-Tag "noindex, nofollow"')),
    writeFile(join(output, 'robots.txt'), 'User-agent: *\nDisallow: /\n'),
  ]);
}
