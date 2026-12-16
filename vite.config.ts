import { defineConfig, type Manifest, type Plugin } from 'vite'
import vue from '@vitejs/plugin-vue'
import path from 'node:path'
import { readFileSync, rmdirSync, unlinkSync, writeFileSync } from 'node:fs'

function checkAuthSplit(): Plugin {
  function source(id: string) {
    const filename = id.split('?')[0]
    return path.isAbsolute(filename) ? path.relative(import.meta.dirname, filename).replaceAll('\\', '/') : ''
  }

  const authSource = /^(?:index\.html|src\/(?:main\.ts|App\.vue|router\/index\.ts|auth\.css|(?:views|components)\/auth\/|components\/common\/(?:CaptchaBox|GlobalLoadingBar)\.vue))/
  const privateSource = /^(?:offline\.html|scripts\/icon-font-loader\.js|src\/(?:layouts\/|views\/(?!auth\/)|components\/(?!auth\/|common\/(?:CaptchaBox|GlobalLoadingBar)\.vue)|router\/console\.ts|api\/(?:operations|clash|reia)\.ts|stores\/(?:user|clash|rateStatus)\.ts|utils\/(?:clashConnections|downloadSession|reiaSubscriptionSync|useClashStream)\.ts|pwa\/|(?:dashboard|clash-ui)\.css))/

  return {
    name: 'aether-check-auth-split',
    apply: 'build',
    generateBundle: {
      order: 'post',
      handler(_, bundle) {
        const chunks = Object.values(bundle).filter(entry => entry.type === 'chunk')
        const guestChunks = new Set<string>()
        const privateChunks = new Set<string>()
        const guestCss = new Set<string>()
        const privateCss = new Set<string>()
        let consoleEntry: string | undefined

        for (const chunk of chunks) {
          const modules = [...chunk.moduleIds, chunk.facadeModuleId ?? ''].map(source)
          const guest = modules.some(module => authSource.test(module))
          const protectedAsset = modules.some(module => privateSource.test(module))
          if (guest && protectedAsset) this.error(`登录和登录后模块同包：${chunk.fileName}`)
          if (guest) {
            guestChunks.add(chunk.fileName)
            chunk.viteMetadata?.importedCss.forEach(file => guestCss.add(file))
          }
          if (protectedAsset) {
            privateChunks.add(chunk.fileName)
            chunk.viteMetadata?.importedCss.forEach(file => privateCss.add(file))
          }
          if (modules.includes('src/router/console.ts')) consoleEntry = chunk.fileName
        }

        if (!guestChunks.size || !consoleEntry) this.error('缺少独立的登录或控制台入口')
        for (const css of guestCss) {
          if (privateCss.has(css)) this.error(`登录和登录后样式同包：${css}`)
        }

        const visited = new Set<string>()
        const visitGuest = (file: string) => {
          if (visited.has(file)) return
          visited.add(file)
          if (privateChunks.has(file)) this.error(`访客入口依赖登录后资源：${file}`)

          const chunk = bundle[file]
          if (chunk?.type !== 'chunk') return
          chunk.imports.forEach(visitGuest)
          const isSessionGate = chunk.moduleIds.some(id => source(id) === 'src/router/index.ts')
          for (const next of chunk.dynamicImports) {
            // The router reaches this single dynamic edge only after confirming the session.
            if (next === consoleEntry && isSessionGate) continue
            visitGuest(next)
          }
        }
        guestChunks.forEach(visitGuest)
      },
    },
  }
}

function offlineAssets(): Plugin {
  return {
    name: 'aether-offline-assets',
    apply: 'build',
    writeBundle: {
      order: 'post',
      handler(output) {
        const directory = output.dir!
        const manifestPath = path.join(directory, '.vite', 'manifest.json')
        const manifest: Manifest = JSON.parse(readFileSync(manifestPath, 'utf8'))
        const assets = new Set<string>()

        function collect(entry: string) {
          const chunk = manifest[entry]
          if (!chunk) throw new Error(`Missing build entry: ${entry}`)
          if (assets.has(chunk.file)) return
          assets.add(chunk.file)
          chunk.css?.forEach(file => assets.add(file))
          chunk.assets?.forEach(file => assets.add(file))
          chunk.imports?.forEach(collect)
        }

        collect('offline.html')
        writeFileSync(path.join(directory, 'offline-assets.json'), JSON.stringify([...assets]))
        unlinkSync(manifestPath)
        rmdirSync(path.dirname(manifestPath))
      },
    },
  }
}

export default defineConfig({
  plugins: [
    vue({
      template: {
        compilerOptions: {
          isCustomElement: tag => tag.startsWith('md-'),
        },
      },
    }),
    checkAuthSplit(),
    offlineAssets(),
  ],
  base: './',
  resolve: {
    alias: {
      '@': path.resolve(import.meta.dirname, 'src'),
    },
  },
  build: {
    outDir: 'dist/assets',
    emptyOutDir: true,
    cssCodeSplit: true,
    manifest: true,
    chunkSizeWarningLimit: 600,
    rolldownOptions: {
      input: {
        index: path.resolve(import.meta.dirname, 'index.html'),
        offline: path.resolve(import.meta.dirname, 'offline.html'),
      },
      output: {
        entryFileNames: 'js/[name]-[hash].js',
        chunkFileNames: 'js/[name]-[hash].js',
        assetFileNames: '[ext]/[name]-[hash].[ext]',
      },
    },
  },
  server: {
    proxy: {
      '/api': {
        target: 'https://next.example.com',
        changeOrigin: true,
      },
      '/komari-proxy': {
        target: 'https://next.example.com',
        changeOrigin: true,
        secure: false,
        rewrite: path => path.replace(/^\/komari-proxy/, ''),
        headers: {
          Referer: 'https://next.example.com',
          Origin: 'https://next.example.com',
        },
      },
    },
  },
})
