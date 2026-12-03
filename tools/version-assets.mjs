import { createHash } from 'node:crypto';
import { readFile, readdir, writeFile } from 'node:fs/promises';
import { join, posix, relative, sep } from 'node:path';

const code = /\.(?:css|js)$/;
const asset = /\.(?:css|js|avif|webp|png|jpe?g|woff2|svg)$/;
const reference = /(["'(=,\s])((?:\/|\.\/)?[a-z\d_./-]+\.(?:css|js|avif|webp|png|jpe?g|woff2|svg))(?=["'(),;\s])/gi;

export async function versionAssets(output) {
  const entries = await readdir(output, { recursive: true, withFileTypes: true });
  const files = entries.filter((entry) => entry.isFile())
    .map((entry) => relative(output, join(entry.parentPath, entry.name)).split(sep).join('/'))
    .sort();
  const versions = new Map(await Promise.all(files.filter((file) => asset.test(file)).map(async (file) => {
    const bytes = await readFile(join(output, file));
    return [file, createHash('sha256').update(bytes).digest('hex')];
  })));
  // Modules and their imports share a version so their dependency changes reach browsers together.
  const codeVersion = createHash('sha256').update(JSON.stringify([...versions])).digest('hex').slice(0, 16);
  await Promise.all(files.filter((file) => code.test(file) || file.endsWith('.html')).map(async (file) => {
    const text = await readFile(join(output, file), 'utf8');
    const next = text.replace(reference, (original, separator, path) => {
      const target = path.startsWith('./') ? posix.join(posix.dirname(file), path) : path.replace(/^\//, '');
      const version = versions.get(target);
      return version ? `${separator}${path}?v=${code.test(target) ? codeVersion : version.slice(0, 16)}` : original;
    });
    if (text !== next) await writeFile(join(output, file), next);
  }));
}
