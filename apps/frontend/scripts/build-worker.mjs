import { createHash } from 'node:crypto'
import { readFile, readdir, writeFile } from 'node:fs/promises'

const directory = new URL('../dist/', import.meta.url)
const template = await readFile(new URL('./service-worker.js', import.meta.url), 'utf8')
const files = ['index.html', 'trifold.svg', 'manifest.webmanifest',
  ...(await readdir(new URL('assets/', directory))).sort().map((file) => `assets/${file}`),
  ...(await readdir(new URL('menu-assets/', directory))).sort().map((file) => `menu-assets/${file}`)]
const hash = createHash('sha256').update(template)
for (const file of files) hash.update(await readFile(new URL(file, directory)))

await writeFile(new URL('service-worker.js', directory), template
  .replace('__CACHE_VERSION__', hash.digest('hex').slice(0, 20))
  .replace('__SHELL_ASSETS__', JSON.stringify(files.map((file) => `/${file}`))))
