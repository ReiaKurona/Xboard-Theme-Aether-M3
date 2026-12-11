export const transportMessages = {
  blocked: '连接被站点安全验证拦截。请刷新页面并完成验证后重试。',
  gateway_missing: '暂时无法连接账户服务，请稍后重试或联系站点管理员。',
  gateway_error: '通信网关暂时不可用，请稍后重试。',
  wasm_unavailable: '无法加载通信模块。请刷新页面，或联系管理员检查主题文件。',
  unavailable: '暂时无法验证登录状态，请重试。',
} as const

export type TransportIssue = keyof typeof transportMessages

export function getTransportIssue(value: unknown): TransportIssue | undefined {
  const code = value && typeof value === 'object' && 'transportCode' in value
    ? value.transportCode
    : value
  if (typeof code === 'string' && Object.prototype.hasOwnProperty.call(transportMessages, code)) {
    return code as TransportIssue
  }
}
