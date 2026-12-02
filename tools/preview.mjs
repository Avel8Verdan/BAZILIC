import { createReadStream } from 'node:fs';
import { stat } from 'node:fs/promises';
import { createServer } from 'node:http';
import { extname, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(fileURLToPath(new URL('../dist/', import.meta.url)));
const port = Number(process.env.BAZILIC_PREVIEW_PORT || 4173);
const mime = {
  '.html': 'text/html; charset=utf-8', '.css': 'text/css; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8', '.txt': 'text/plain; charset=utf-8',
  '.xml': 'application/xml; charset=utf-8', '.png': 'image/png', '.jpg': 'image/jpeg',
  '.avif': 'image/avif', '.webp': 'image/webp', '.woff2': 'font/woff2', '.ico': 'image/x-icon',
};

async function existingFile(path) {
  const entry = await stat(path).catch(() => null);
  return entry?.isFile() ? entry : null;
}

await stat(resolve(root, 'index.html'));
createServer(async (request, response) => {
  if (!['GET', 'HEAD'].includes(request.method)) {
    response.writeHead(405, { Allow: 'GET, HEAD' }).end();
    return;
  }
  let pathname;
  try {
    pathname = decodeURIComponent(new URL(request.url, 'http://127.0.0.1').pathname);
  } catch {
    response.writeHead(400).end();
    return;
  }
  if (pathname.split('/').some((part) => part.startsWith('.')) || pathname.includes('\\') || pathname.includes('\0')) {
    response.writeHead(404).end();
    return;
  }
  const file = resolve(root, `.${pathname.endsWith('/') ? `${pathname}index.html` : pathname}`);
  if (!file.startsWith(`${root}${sep}`)) {
    response.writeHead(404).end();
    return;
  }
  const entry = await existingFile(file);
  if (!entry && await existingFile(resolve(file, 'index.html'))) {
    response.writeHead(308, { Location: `${pathname}/` }).end();
    return;
  }
  const body = entry ? file : resolve(root, '404.html');
  const info = entry ?? await existingFile(body);
  response.writeHead(entry ? 200 : 404, {
    'Content-Type': mime[extname(body)] ?? 'application/octet-stream',
    'Content-Length': info?.size ?? 0,
    'Cache-Control': 'no-store',
  });
  if (!info || request.method === 'HEAD') response.end();
  else createReadStream(body).on('error', () => response.destroy()).pipe(response);
}).listen(port, '127.0.0.1', () => console.log(`http://127.0.0.1:${port}/`));
