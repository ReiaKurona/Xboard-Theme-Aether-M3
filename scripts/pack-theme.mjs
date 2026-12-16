import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const rootDir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const distDir = path.join(rootDir, 'dist')
const assetsDir = path.join(distDir, 'assets')
const html = fs.readFileSync(path.join(assetsDir, 'index.html'), 'utf8')
const wasmDir = path.join(assetsDir, 'wasm')
if (!fs.existsSync(wasmDir) || !fs.readdirSync(wasmDir).some(file => file.endsWith('.wasm'))) {
  throw new Error('构建结果中缺少 WASM 通信库，请先运行 npm run build。')
}
const tags = html.match(/<script type="module"[^>]*><\/script>|<link rel="(?:stylesheet|modulepreload)"[^>]*>/g)
if (!tags?.some(tag => tag.startsWith('<script'))) {
  throw new Error('构建结果中缺少登录入口，请先运行 npm run build。')
}

const assetTags = tags.map(tag => tag.replace(/(src|href)="\.\//g, '$1="/theme/{{$theme}}/assets/'))

const bladeTemplate = `<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="referrer" content="no-referrer">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>{{$title}}</title>
  <link rel="icon" href="/theme/{{$theme}}/assets/app-icon-192.png" type="image/png">
  @php
    $swSrc = public_path('theme/' . $theme . '/assets/sw.js');
    $swDst = public_path('sw.js');
    if (is_readable($swSrc) && (!is_readable($swDst) || hash_file('sha256', $swSrc) !== hash_file('sha256', $swDst))) {
      $temporarySw = @tempnam(public_path(), 'aether-sw-');
      if ($temporarySw !== false) {
        if (@copy($swSrc, $temporarySw)) {
          @chmod($temporarySw, 0644);
          @rename($temporarySw, $swDst);
        }
        if (is_file($temporarySw)) {
          @unlink($temporarySw);
        }
      }
    }
    $siteSettings = [
      'title' => $title,
      'description' => $description,
      'assets_path' => '/theme/' . $theme . '/assets',
      'background_url' => $theme_config['background_url'] ?? '',
      'logo' => $logo,
      'custom_html' => $theme_config['custom_html'] ?? '',
      'komari_enabled' => (string) ($theme_config['komari_enabled'] ?? '0') === '1',
      'komari_url' => $theme_config['komari_url'] ?? '',
      'download_center_url' => $theme_config['download_center_url'] ?? '',
      'activity_float_enabled' => (string) ($theme_config['activity_float_enabled'] ?? '1') === '1',
      'activity_custom_code' => $theme_config['activity_custom_code'] ?? '',
      'custom_icon_url' => $theme_config['custom_icon_url'] ?? '',
    ];
  @endphp
  <script>
    window.routerBase = '/';
    window.settings = @json($siteSettings, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
  </script>
  ${assetTags.join('\n  ')}
</head>
<body>
  <div id="app"></div>
</body>
</html>`

fs.writeFileSync(path.join(distDir, 'dashboard.blade.php'), bladeTemplate)
fs.copyFileSync(path.join(rootDir, 'theme.config.json'), path.join(distDir, 'config.json'))

function packZip(cwd, name, files, exclude) {
  const zipPath = path.join(cwd === distDir ? rootDir : cwd, name)
  const temporaryZip = zipPath.replace(/\.zip$/, `-${process.pid}.tmp.zip`)
  try {
    if (process.platform === 'win32') {
      const exclusions = exclude ? [`--exclude=${exclude}`] : []
      execFileSync('tar.exe', ['-a', '-cf', temporaryZip, ...exclusions, ...files], { cwd })
    } else {
      const exclusions = exclude ? ['-x', exclude] : []
      execFileSync('zip', ['-q', '-r', temporaryZip, ...files, ...exclusions], { cwd })
    }
    fs.renameSync(temporaryZip, zipPath)
    console.log(`已生成 ${zipPath}`)
  } finally {
    fs.rmSync(temporaryZip, { force: true })
  }
}

packZip(distDir, 'MD3-Theme.zip', ['assets', 'dashboard.blade.php', 'config.json'], 'assets/index.html')
const pluginsDir = path.join(rootDir, 'Plugin')
packZip(pluginsDir, 'ThemeApiAdapter.zip', ['ThemeApiAdapter'])
packZip(pluginsDir, 'AdaptiveUserRate.zip', ['AdaptiveUserRate'])
