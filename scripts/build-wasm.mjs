import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const rootDir = fileURLToPath(new URL('../', import.meta.url))
const crate = path.join(rootDir, 'wasm', 'transport')
const output = path.join(rootDir, 'src', 'wasm-bindings')
const bindgen = process.env.AETHER_WASM_BINDGEN || 'wasm-bindgen'
const version = '0.2.129'

try {
  if (execFileSync(bindgen, ['--version'], { encoding: 'utf8' }).trim() !== `wasm-bindgen ${version}`) {
    throw new Error('wasm-bindgen version mismatch')
  }
} catch {
  console.error(`请先安装 wasm-bindgen CLI ${version}，或用 AETHER_WASM_BINDGEN 指向对应的可执行文件。`)
  process.exit(1)
}

execFileSync('cargo', [
  'build', '--locked', '--release', '--target', 'wasm32-unknown-unknown',
  '--manifest-path', path.join(crate, 'Cargo.toml'),
  '--target-dir', path.join(crate, 'target'),
], { stdio: 'inherit' })
execFileSync(bindgen, [
  '--target', 'web', '--omit-default-module-path', '--out-dir', output, '--out-name', 'transport',
  path.join(crate, 'target', 'wasm32-unknown-unknown', 'release', 'aether_transport.wasm'),
], { stdio: 'inherit' })
