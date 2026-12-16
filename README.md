*<small>项目包含AI创作的内容</small>*

# 🌌 Xboard MD3 : Next-Gen Theme & Binary Accelerator

从 1.6.0 起，访问登录页时按需加载登录、注册和找回密码界面。服务端会话验证通过后，浏览器才加载控制台。首页提供套餐、配置链接和客户端 App，服务器状态可从导航栏查看。

1.7.0 使用 Rust WASM 通信库。Vue 传入操作编号和参数。WASM 使用浏览器 Web Crypto 加密操作编号，再通过 HTTPS 向统一网关发出请求。真实 Xboard 路径和允许的 HTTP 方法只存在后端插件的映射表中。

1.9.0 配合 Theme API Adapter 1.2.0 优先使用 `/-/channel`。旧插件仍可用原入口完成公钥握手。已经提交的操作不会切换入口重发。登录后可在 [本机客户端](docs/reia-integration.md) 中管理线路、安装配置或查看实时状态。

1.11.1 在「我的套餐」显示网络突发积分，也可在「服务器状态」逐台查询。升级到 AdaptiveUserRate 1.5.0 后，每个账号在所有服务器共用同一个积分余额。主题查询需要 Theme API Adapter 1.3.0。

> 基于 **Google Material Design 3** 设计语言打造的次世代网络管理面板开源主题。
> 搭载全新 **MessagePack** 二进制化json传输加速引擎，并内嵌 E2EE 零知识资源管理中心接口与 Komari 探针无特权安全遥测系统。

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](https://opensource.org/licenses/MIT)
[![Vue 3](https://img.shields.io/badge/Vue-3.5.44+-brightgreen.svg)](https://vuejs.org/)
[![Vite](https://img.shields.io/badge/Vite-8.3.4+-purple.svg)](https://vitejs.dev/)
[![Node](https://img.shields.io/badge/Node.js-24-green.svg)](https://nodejs.org)
[![TypeScript](https://img.shields.io/badge/TypeScript-6.0.3-blue.svg)](https://www.typescriptlang.org/)
[![Material 3](https://img.shields.io/badge/Material%20Design-3%20Expressive-blue.svg)](https://m3.material.io/)


---

<div align="center">

##  界面视觉预览 (UI Showcase)

<table width="100%">
  <thead>
    <tr>
      <th width="15%" align="center">设备端 / 模式</th>
      <th width="42.5%" align="center"> 浅色模式 (Light Mode)</th>
      <th width="42.5%" align="center"> 深色模式 (Dark Mode)</th>
    </tr>
  </thead>
  <tbody>
    <!-- 第一行：PC 端样式 (横屏 16:9) -->
    <tr>
      <td align="center"><b> PC 端样式</b></td>
      <td align="center">
        <a href="./docs/6296339910851498825.png" target="_blank">
          <img src="./docs/6296339910851498825.jpg" alt="PC 端浅色模式" width="100%" style="border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.08);" />
        </a>
      </td>
      <td align="center">
        <a href="./docs/6296339910851498826.jpg" target="_blank">
          <img src="./docs/6296339910851498826.jpg" alt="PC 端深色模式" width="100%" style="border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.3);" />
        </a>
      </td>
    </tr>
    <!-- 第二行：手机端样式 (竖屏限制最大宽度，防止竖向撑爆屏幕) -->
    <tr>
      <td align="center"><b> 手机端样式</b></td>
      <td align="center">
        <a href="./docs/6296339910851498828.jpg" target="_blank">
          <img src="./docs/6296339910851498828.jpg" alt="手机端浅色模式" width="62%" style="border-radius: 16px; box-shadow: 0 4px 12px rgba(0,0,0,0.08);" />
        </a>
      </td>
      <td align="center">
        <a href="./docs/6296339910851498827.jpg" target="_blank">
          <img src="./docs/6296339910851498827.jpg" alt="手机端深色模式" width="62%" style="border-radius: 16px; box-shadow: 0 4px 12px rgba(0,0,0,0.3);" />
        </a>
      </td>
    </tr>
  </tbody>
</table>

</div>

---

##  核心特性亮点

### 1. 登录按需加载与离线控制台

- 登录页免于加载控制台模块、活动和自定义页脚。Xboard 直接托管的静态文件仍可通过公开 URL 获取。
- 兼容邮件登录和邀请码。面板请求由 ThemeApiAdapter 的操作白名单转发，继续执行 Xboard 的路由鉴权。浏览器可检查公开网关、请求参数、响应及第三方服务 URL。
- 登录后自动缓存离线界面与最近同步的套餐、到期时间和用量。配置链接、登录凭据和原始 API 响应不写入离线缓存。退出或切换账号会清除对应的本地摘要。

### 2. 纯正 MD3 物理动效与液态美学
- **真·液态玻璃 (Liquid Glass)**：底栏与顶栏摒弃生硬的单层高斯模糊，采用比背景深 10% 的物理胶质基底，配备边缘 $1.5\text{px}$ 棱镜水滴彩虹色散光折射（Rainbow Dispersion）。
- **非线性物理弹簧动画 (Spring Physics)**：采用 `cubic-bezier(0.34, 1.56, 0.64, 1)` 弹性超调曲线，侧边栏与底栏之间具备平滑流动形变，支持任意时刻动作打断并无缝平滑反弹。
- **阶梯色调表面 (Tonal Elevation)**：暗黑模式彻底清除所有突兀的白色描边线，完全依靠 `surface-container` 层次承托。

### 3. 透明 MessagePack 二进制传输
- 配合专属 companion 插件 `ThemeApiAdapter`，前端使用 `Accept: application/msgpack`。
- 接口授权依赖 Xboard 服务端的鉴权与权限检查。
- **性能飞跃**：网络传输体积减少 30%~50%，前端直接于内存中解析 TypedArray，彻底解决大 JSON 词法解析阻塞主线程导致的掉帧。

### 4. Google 风格多账号免密无缝热切换
- 顶栏配备高保真 Google Account 面板，支持在同一设备内无感暂存与切换多个账户凭证，切换耗时 $<50\text{ms}$。
- 具备完善的退出策略：支持“仅退出当前账号并自动切至备用”或“彻底清空本机全量凭据”。

### 5. 自由布局控制中心 (Dashboard Sandbox)
- 4×4 弹性栅格引擎，允许用户拖拽卡片、调节卡片尺寸（4×2 全宽 / 2×2 半宽），支持卡片显隐与一键重置，配置本地持久化。
- 原生 SVG 流量时序图表：按自然日精确聚合、自适应双 Y 轴量化刻度、叠加累计总量平滑走势曲线。

### 6. 零知识 E2EE 加密下载中心
- 原生集成软件分发中心，前端基于 Web Crypto API 进行 **AES-256-GCM 硬件并行解密**。
- 支持**Service Worker 虚拟切片流媒体 (`sw.js`)**串流为视频内容快速在线串流提供支持：拦截浏览器 Range 请求，结合启发式速率预测、滑动窗口背压流控与零内存拷贝切片，支持 4K 视频边下边解密边播放，即使拖拽倒放也能自动无感补块，并同步集成 WebSocket 全网同屏弹幕。

### 7. 安全无特权 Komari 探针遥测
- 原生接入母机物理监控，采用只读免密 JSON-RPC 2.0 规范，全端无特权泄露。
- 移动端自动转为向上滑出的圆角抽屉，支持手势下拉跟手关闭。

### 8. 其他
- 页面标题灵动岛有隐藏彩蛋，配合下载中心创建music并上传音频文件即可实现......


---

##  项目架构组成

```text
├── Plugin/
│   ├── ThemeApiAdapter/     # [后端插件] Xboard 主题通信网关
│   └── AdaptiveUserRate/    # [可选插件] 动态限速与积分查询
├── src/                     # [前端源码] Vue 3.5 + TypeScript + Vite 主题工程
├── wasm/
│   └── transport/           # [通信源码] Rust WASM
├── public/
│   └── sw.js                # [流媒体核心] E2EE 虚拟切片流控 Service Worker
├── scripts/
│   ├── build-wasm.mjs       # [构建流水线] 编译 WASM 和生成前端绑定
│   └── pack-theme.mjs       # [构建流水线] 生成主题和后端插件 ZIP
├── theme.config.json        # [主题配置元文件] Xboard 后台可视设置项声明
└── API-GuideBook.md         # [开发文档] Xboard 客户端 API 参考
```

---

##  部署与安装指南

部署时先安装 **后端通信插件**，再安装 **前端主题包**。需要动态限速查询时同时安装 **AdaptiveUserRate**。

### 第一步 安装 ThemeApiAdapter 1.3.0

启用 PHP OpenSSL 扩展，并保证 Xboard 可写 `storage/app/theme-api-adapter/`。首次请求会在这个非公开目录生成网关私钥。多实例部署需要共享这个目录。通过 HTTPS 提供面板，并让请求转发规则允许 `GET /-/channel/key` 和 `POST /-/channel/{cipher}`。静态服务器可把 `.wasm` 配置为 `application/wasm`，以启用流式编译。

1. 进入 Releases 页面下载 `ThemeApiAdapter.zip`，或在仓库根目录运行 `npm run pack`，使用生成的 `Plugin/ThemeApiAdapter.zip`；
2. 登录 Xboard 管理后台 -> **插件管理** -> 点击 **上传插件**，上传 ZIP 文件；
3. 点击 **启用** 插件；
4. **重启后端服务**（由于 Xboard 基于 Swoole/Octane 常驻内存，必须重载进程）：
   ```bash
   # 若为 Docker 部署：
   docker restart xboard
   # 若为宿主机原生运行：
   php artisan octane:reload
   ```

网关仅分发主题需要的操作。Xboard 原有公开接口的访问规则由服务器配置管理。下载中心、Komari 和音乐服务使用各自的公开地址。

需要显示限速与积分时，在同一面板上传并启用 `AdaptiveUserRate.zip`。查询沿用 AdaptiveUserRate 对当前账号的鉴权和频率限制，数据随服务器正常上报周期更新。[AdaptiveUserRate 配置说明](Plugin/AdaptiveUserRate/README.md)

节点持续使用 REST 或日志出现 `malformed ws or wss URL` 时，可按 [WebSocket 连接排查](Plugin/AdaptiveUserRate/README.md#websocket-连接排查) 核对面板下发的地址和节点日志。

### 第二步：安装前端主题 `MD3-Theme`

1. 进入 Releases 页面下载最新的 `MD3-Theme.zip`；
2. 登录 Xboard 管理后台 -> **主题管理** -> 点击 **上传主题**；
3. 在主题列表中找到 `MD3-Theme`，点击 **切换使用**；
4. 点击该主题的 **配置 / 设置**，根据需求调整后台选项并保存。

### PWA 部署

使用 HTTPS，在浏览器登录一次，等待控制台显示“离线界面已缓存”。浏览器支持时可选择“安装控制台 App”。iPhone 或 iPad 可通过 Safari 的分享菜单添加到主屏幕。断网时重新打开站点或已安装的 App 可查看套餐摘要，互动功能需要恢复联网。

站点根路径 `/sw.js` 需要提供当前主题包内的 `assets/sw.js`，并以 JavaScript 内容类型返回。主题模板会在 Xboard 的 public 目录可写时自动更新。有独立静态文件部署或只读挂载时，将主题包内的文件同步到该路径即可。

### 构建 WASM 与打包

从源码打包请先完成[本地开发环境配置](#本地二次开发指南)，然后在仓库根目录运行 `npm run pack`。主题 ZIP 已包含编译后的 WASM。

### 第三步：配置独立安全下载存储中心 (可选)

若需要使用主题内的“独立软件库”与“零知识 E2EE 视频播放器”，需配套部署后端 Node.js 存储服务：
- 存储方案服务端项目仓库：👉 **[ReiaDown-Secure-Storage](https://github.com/ReiaKurona/ReiaDown-Secure-Storage)**
- 部署好后，将服务域名（例如 `https://install.example.com`）填入本主题设置中的 `下载中心 Node 服务地址` 即可。

---

##  主题设置项解析 (`theme.config.json`)

在 Xboard 后台【主题管理】->【设置】中可进行结构化定制：

| 配置项标签 | 字段名 | 类型 | 说明 |
| :--- | :--- | :--- | :--- |
| **自定义页脚 HTML** | `custom_html` | textarea | 在登录后的控制台载入自定义脚本和挂件 |
| **站点背景图 URL** | `background_url` | input | 覆盖全站主体的背景图片链接 |
| **开启 Komari 探针监控** | `komari_enabled` | select | 是否在服务器状态页展示实时监控 |
| **Komari 探针公开地址** | `komari_url` | input | 你的探针访问端点，如 `https://stat.example.com` (末尾勿加斜杠) |
| **下载中心 Node 服务地址** | `download_center_url` | input | 专属加密资源库 API 地址，如 `https://install.example.com` |
| **开启全站活动悬浮窗** | `activity_float_enabled` | select | 当有活动时，是否在非首页右下角呈现 75% 不透明度 FAB 按钮 |
| **活动自定义代码** | `activity_custom_code` | textarea | 支持万能 HTML/CSS/JS 注入，使用一组 ````` ```` ```` `````包裹实现多活动分卡 |
| **自定义 MD 图标库 / 字体地址** | `custom_icon_url` | input | 控制台可使用自定义 CSS 或 WOFF2，省略时使用内置图标字体 |

###  多活动语法注入示例
在“活动自定义代码”文本框中输入：

`````html
````
<!-- 活动 1 -->
<div style="padding: 16px; text-align: center;">
  <h3 style="color: #38bdf8;">🎮 玩游戏领权益</h3>
  <p>每日打卡参与小游戏！领取福利</p>
</div>
````
````
<!-- 活动 2 -->
<div style="padding: 16px; text-align: center;">
  <h3 style="color: #f472b6;">🎁 限时特惠</h3>
  <p>单笔充值满 100 元赠送 20 元余额！</p>
</div>
````
`````
前端引擎会自动将其隔离沙盒化并渲染为 **活动 1**、**活动 2** 两张独立卡片，严格防样式溢出，并为内嵌弹窗放行全屏穿透。

---

##  本地二次开发指南

### 1. 准备本地环境

安装 Node.js 24、npm 和 Rust 稳定工具链（含 `rustup`、`cargo`）。生成 ZIP 时，Windows 需要 `tar.exe`，macOS 和 Linux 需要 `zip`。

首次在本机开发时运行以下命令。Vue、Vite 和 TypeScript 依赖由 `npm ci` 按锁文件安装。

```sh
git clone https://github.com/ReiaKurona/Xboard-Theme-Aether-M3.git
cd Xboard-Theme-Aether-M3
rustup target add wasm32-unknown-unknown
cargo install wasm-bindgen-cli --version 0.2.129 --locked
npm ci
```

如果已下载 `wasm-bindgen` 0.2.129，可通过 `AETHER_WASM_BINDGEN` 指定其可执行文件的绝对路径。通过 Cargo 安装时，请确保 `wasm-bindgen --version` 能在当前终端运行。

### 2. 本地开发与联调代理

在 `vite.config.ts` 的 `server.proxy` 中，把以下入口指向已启用 Theme API Adapter 的 Xboard 测试后端。

```typescript
server: {
  proxy: {
    '/-/channel': {
      target: 'https://your-xboard-site.com',
      changeOrigin: true,
    },
    '/api': {
      target: 'https://your-xboard-site.com',
      changeOrigin: true,
    },
  },
}
```

`npm run dev` 会先生成 WASM，再启动 Vite。打开终端打印的本地地址（通常为 `http://localhost:5173/`），使用测试账号登录验证控制台。

```sh
npm run dev
```

通信库源码在 `wasm/transport/src/lib.rs`，Vue 调用入口在 `src/api/transport.ts`，服务端操作表在 `Plugin/ThemeApiAdapter/Controllers/GatewayController.php`。修改 Rust 源码后，重新运行 `npm run build:wasm` 生成绑定。

### 3. 一键编译与规范打包

发布时先更新 `theme.config.json` 的 `version`，再在仓库根目录运行。

```sh
npm run pack
```

`npm run pack` 会依次编译 Rust WASM、生成前端绑定、运行 Vue 类型检查、构建前端并生成以下 ZIP。`npm run build:theme` 也会执行同一流程。

| 产物 | 内容与用途 |
| --- | --- |
| `MD3-Theme.zip` | 包含 `dashboard.blade.php`、`config.json` 和 `assets/`（含 WASM）。上传到 Xboard 的主题管理。 |
| `Plugin/ThemeApiAdapter.zip` | 包含后端通信网关。上传到 Xboard 的插件管理。 |
| `Plugin/AdaptiveUserRate.zip` | 可选的动态限速和积分插件。上传到 Xboard 的插件管理。 |

只需要构建产物时可运行 `npm run build`，输出在 `dist/assets/`。只需要重编译通信库时可运行 `npm run build:wasm`。

---

# 免责声明（Disclaimer）

**提醒您：本开源项目仅供网络技术研究、企业内部组网及在依法合规批准的国家/地区的运营或学术教学演示场景使用。** 

任何个人、企业或组织（以下统称“使用者”）在下载、克隆、安装、部署、修改或以其他方式使用本项目源码及相关构建物前，请务必仔细阅读并充分理解本声明的各项条款。**继续使用本项目即视为您已完全知悉、理解并自愿接受本声明的全部约束：**

*   **技术中立与非服务性质**：本项目仅为一个纯粹的开源网络管理面板前端技术框架，本身不提供任何虚拟专用网络（VPN）、网络代理、跨境通信等实际网络接入服务，亦不包含任何内置的网络节点、带宽或中转资源。
*   **按现状提供与无 SLA 保证（AS IS）**：本项目以开源形式“按现状”（AS IS）提供，研发方不提供任何形式的明示或暗示保证。研发方明确拒绝承诺任何**服务等级协议（SLA）**，不对本项目的可用性、稳定性、持续性、无故障运行以及特定商业用途的适用性做出任何承诺或担保。因软件缺陷、系统崩溃或中断导致的任何损失，均由使用者自行承担。
*   **运营资质与完全合规义务**：使用者若利用本项目代码或衍生版本进行任何形式的商业运营、分销或公开服务，必须自行确保已取得其所在国家/地区及服务覆盖境内所有必要的电信增值业务许可（如 ICP、EDI 等）、网络安全审查，以及有关行政部门的审批、登记或备案。
*   **严禁用于违法及侵权活动**：使用者利用本项目搭建或运营的网络服务，必须严格遵守相关法律法规。严禁利用本项目从事、协助或教唆他人进行危害国家安全、网络诈骗、洗钱、侵犯他人隐私或非法跨境传输未经审查的网络数据等活动。
*   **研发方免责**：本项目的开发者、贡献者及权利人（以下统称“研发方”）仅作为开源代码的非盈利创作者与分享者，仅作技术研究与学术交流使用，从未亦不会参与任何使用者的实际部署与运营等商业活动。研发方对使用者的任何违法、违规、侵权、数据泄露、欠费停机或因软件本身漏洞导致的任何后果，**在法律允许的最大范围内免除全部责任**，不承担任何直接、间接、附带、特别或衍生性的法律责任（包括但不限于行政处罚、刑事追责、民事赔偿或商业信誉受损）。
。


##  开源许可证
本项目遵循 [MIT License](LICENSE) 协议开源。




