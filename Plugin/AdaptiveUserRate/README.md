# 动态用户限速

插件在 Xboard 面板运行，根据出口 Xboard-Node 上报的上下行字节计算账号积分，并把限额下发给节点执行。**每个账号在所有服务器上共用一个积分余额和一个动态限速档位。** 每台服务器再按自己的额定速率和档位计算实际限额，入口整形独立管理链路总速率。

| 账号累计的等效满载时间（默认） | 每台服务器上的动态速率上限 |
| --- | --- |
| 10 分钟 | 节点配置速率的 80% |
| 20 分钟 | 节点配置速率的 50% |
| 30 分钟 | 50 Mbps |

每个账号初始有 100 分网络突发积分。各服务器以套餐限速和服务器额定速率中较低的一项为基准，分别换算上传和下载占用率。面板将各服务器的同方向占用相加，取较大的一侧计分，按 100% 封顶。默认 4% 以内不扣分。各批上报的字节增量都会保留到结算，短时超额同样按正常速率扣分。最近 10 分钟内，同一占用强度累计达到「持續占用門檻」后，当前仍有的这部分超额占用按 4 倍扣分。默认门槛为 45%，因此每次下载一分钟、停一分钟的模式也能达到持续判定。确切的降档时间取决于下载速率、上报时序和回充配置。

积分默认按账号每日 100 分的速度回充，与可用服务器数量无关。积分降至 0、−10、−20 时依次降档，各档间按配置的 Mbps 步长折减。积分回升至 −17、−7、+3 时逐档恢复。从最低积分 −20 完全空闲到解除动态限速，默认约需 5.5 小时。限速期间任一服务器的有效采样达到该服务器生效上限的 90% 时暂停回充。套餐限额和动态限额同时存在时，取较低一项作为生效限速。

通过 Xboard 的流量处理钩子接收节点上报。近期速率按接收间隔估算，并单独保存每位用户最近一次采样的时间。定时结算合并尚未处理的流量上报，同一批字节只结算一次。上报与用户列表下发使用独立的锁。未结算上报最多保留 10 分钟，积分缓存保留 7 天。持久性取决于面板的共享缓存配置，插件无需修改用户表。

从 1.4.x 升级时，使用符合当前策略的旧记录中最低的积分作为共享余额，同分时沿用更高档位。各节点旧的持续占用历史从升级后重新汇总。

## 安装

1. 在 Xboard 插件管理上传 ZIP。
2. 打开总开关后自动管控所有已启用的 **Xboard 出口节点**。通常只需填写统一的额定速率。某个节点需要不同速率时，可用 `12:180, 13:150` 按节点 ID 覆写。没有手动覆写时，使用 Hysteria 或已启用 Brutal 的节点带宽配置，两方向不同时以较低值作为单用户速率策略的基准。其他节点使用统一额定速率。入口内核整形独立执行。
3. 启用插件后重启 Xboard 容器，让 PHP 常驻进程加载新代码。更新或停用插件也按现有部署方式重启容器。

可分别设置可持续使用比例、每日回充积分、各档等效满载时长、限速比例和最低速率。满载秒数按档位严格递增。总开关可随时关闭策略，并通过定时同步解除现有动态限额。「使用者作用域」从面板读取权限组和套餐。选择一个「加入」或「移除」项目后保存即可更新范围，再次打开设置可继续调整。可累积任意数量的项目，符合任一项即生效。选择「清空选择并暂停套用」后没有用户受控。保存后，运行中的插件会在后续请求或定时同步读取新配置。修改策略、作用域或节点额定速率后，受影响节点的积分重新计算，旧限额随下一次同步解除。

插件使用 `traffic.process.before` 读取流量上报，使用 `server.users.get` 给后端返回该节点的限额。面板原有计划与用户资料无需迁移。定时任务每分钟检查是否需要向在线 WebSocket 节点推送限速，轮询节点在下次拉取用户配置时应用。面板和 WebSocket 进程需使用同一共享缓存，并保持 Xboard 的定时任务运行。

## 调整采样与积分频率

| 设置位置 | 参数 | 推荐起点 |
| --- | --- | --- |
| Xboard 节点设置 | `server_push_interval` | 15 秒 |
| XBNode 本地（需要单节点覆盖时） | `node.push_interval` | 15 秒 |
| AdaptiveUserRate 设置 | 「積分結算週期」 | 20 秒，可选 10、20、30 或 60 秒 |
| AdaptiveUserRate 设置 | 「持續占用門檻」 | 最近 10 分钟内占用时间的 45%，可设 20–100% |

节点在启动时读取上报周期，本地显式配置优先。修改上报周期后重启对应 XBNode，再通过日志或「服务器状态」的采样时间确认实际频率。结算周期由 Laravel 定时任务驱动，支持分钟内重复运行。调快结算可以缩短积分延迟，能够统计的流量依然取决于实际收到的上报。页面可手动刷新，刷新动作读取已有采样。[XBNode 上报定时器](https://github.com/cedar2025/Xboard-Node/blob/dev/internal/service/service.go#L184) · [Laravel 秒级任务](https://laravel.com/docs/12.x/scheduling#sub-minute-scheduled-tasks)

## REST 查询

登录后请求 `GET /api/v1/adaptive-user-rate/status`，沿用面板用户 API 的认证。版本 2 的 `data` 仍按当前账号列出可用节点，新增 `credit_min`、`credit_thresholds`、`dynamic_limit_mbps` 和 `discount_percent`。`policy_limits_mbps` 按顺序列出三档策略限额。采样时间为 Unix 秒，速率为上报区间均值。没有新样本时速率及采样时间为 `null`，插件未限速时 `dynamic_limit_mbps` 为 `null`。

Aether 主题可在「服务器状态」按服务器查询限速与积分。使用插件 1.5.0 时，所有服务器返回相同的账号余额和档位。「我的套餐」显示该余额及一台服务器的生效限速。主题 1.11.1 兼容旧插件的逐台积分，旧版本数据取积分最低的一台，同分时优先展示限速档位更高的一台。主题通过 Theme API Adapter 1.3.0 及以上的加密网关调用此接口。

## WebSocket 连接排查

如果 XBNode 日志出现 `dial: malformed ws or wss URL`，先检查 Xboard 面板下发的 `websocket.ws_url`。曾出现面板把普通 HTTPS 入口 `https://panel.example.com` 直接下发给节点，缺少 WebSocket 协议和 `/ws` 路径。XBNode 会继续通过 REST 工作，所以 REST 上报正常时也可能没有 WSS 控制连接。

1. 在 Xboard 节点设置中启用 WebSocket（`server_ws_enable`），将 `server_ws_url` 设为完整的 `wss://panel.example.com/ws`，域名换成节点可以访问且 TLS 证书有效的面板域名。
2. 如使用 Nginx 或其他反向代理，确认 `/ws` 转发到 Xboard 的 WebSocket 入口，并允许 HTTP/1.1 Upgrade，保留 `Upgrade` 和 `Connection` 请求头。如果已下发正确 URL 但握手仍失败，再检查反代和面板 WebSocket 进程的日志。
3. 机器模式下，XBNode 在启动时读取 WSS 地址。确认面板下发了正确地址后，在维护时段重启节点服务。重启会短暂中断该出口的现有连接。[XBNode 机器模式实现](https://github.com/cedar2025/Xboard-Node/blob/dev/internal/machine/machine.go)

   ```bash
   sudo systemctl restart xboard-node
   sudo systemctl is-active xboard-node
   sudo journalctl -u xboard-node --since "5 minutes ago" --no-pager
   ```

4. 检查日志是否出现 `ws connected`，并确认面板收到了该机器的 WebSocket 连接。XBNode 的流量上报仍通过 REST，WSS 连接主要用于推送配置和用户变更。[XBNode 流量上报实现](https://github.com/cedar2025/Xboard-Node/blob/dev/internal/controlplane/machine.go#L128)
