import { chmod, copyFile, cp, mkdir, mkdtemp, readFile, readdir, rename, rm, writeFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { applyHomeMetadata, buildPageFiles } from './site-pages.mjs';
import { versionAssets } from './version-assets.mjs';

const root = fileURLToPath(new URL('../', import.meta.url));
const stagingBuild = process.argv.includes('--staging');
const outputDirectory = stagingBuild ? 'dist-staging' : 'dist';
const destination = resolve(root, outputDirectory);
const staging = await mkdtemp(join(root, '.tmp-dist-'));
const rootFiles = [
  'styles.css', 'app.js', 'booking.js', 'gallery-layout.js', 'photo-data.js',
  'hero-shadows.js', 'water-motion.js', 'photo-motion.js', 'clouds-motion.js',
];

async function copy(relativePath, outputPath = relativePath) {
  const target = join(staging, outputPath);
  await mkdir(dirname(target), { recursive: true });
  await copyFile(join(root, relativePath), target);
}

try {
  await Promise.all([
    ...rootFiles.map((file) => copy(file)),
    ...(!stagingBuild ? [copy('booking-submit.js')] : []),
    copy('hosting/.htaccess', '.htaccess'),
    cp(join(root, 'assets/fonts'), join(staging, 'assets/fonts'), { recursive: true }),
    cp(join(root, 'assets/responsive'), join(staging, 'assets/responsive'), {
      recursive: true,
      filter: (source) => !source.endsWith('manifest.json') && !source.endsWith('.DS_Store'),
    }),
  ]);
  const publicDir = join(root, 'public');
  const publicFiles = await readdir(publicDir).catch((error) => {
    if (error.code === 'ENOENT') return [];
    throw error;
  });
  for (const file of publicFiles) {
    await cp(join(publicDir, file), join(staging, file), { recursive: true, errorOnExist: true, force: false });
  }
  const home = await readFile(join(root, 'index.html'), 'utf8');
  await writeFile(join(staging, 'index.html'), applyHomeMetadata(home), { flag: 'wx' });
  await buildPageFiles(staging);
  if (stagingBuild) {
    const { prepareStaging } = await import('../staging/build.mjs');
    await prepareStaging(root, staging);
  }
  await versionAssets(staging);
  await chmod(staging, 0o755);
  await rm(destination, { recursive: true, force: true });
  await rename(staging, destination);
  console.log(`Готово: ${outputDirectory}/`);
} finally {
  await rm(staging, { recursive: true, force: true });
}
