import type { RouteRecordRaw } from 'vue-router'
import '../../scripts/icon-font-loader.js'

export const consoleRoutes: RouteRecordRaw = {
  path: '/',
  component: () => import('../layouts/DashboardLayout.vue'),
  redirect: '/dashboard',
  children: [
    { path: 'dashboard', name: 'Dashboard', component: () => import('../views/dashboard/Home.vue') },
    { path: 'profile', name: 'Profile', component: () => import('../views/profile/Index.vue') },
    { path: 'plan', name: 'Plan', component: () => import('../views/plan/Index.vue') },
    { path: 'order', name: 'OrderList', component: () => import('../views/order/Index.vue') },
    { path: 'order/:trade_no', name: 'OrderDetail', component: () => import('../views/order/Detail.vue') },
    { path: 'servers', name: 'Servers', component: () => import('../views/servers/Index.vue') },
    { path: 'knowledge', name: 'Knowledge', component: () => import('../views/knowledge/Index.vue') },
    { path: 'tickets', name: 'Tickets', component: () => import('../views/tickets/Index.vue') },
    { path: 'invite', name: 'Invite', component: () => import('../views/invite/Index.vue') },
    { path: 'download', name: 'DownloadCenter', component: () => import('../views/download/Index.vue') },
    { path: 'activities', name: 'Activities', component: () => import('../views/activities/Index.vue') },
    {
      path: 'client',
      component: () => import('../views/clash/ClientView.vue'),
      redirect: { name: 'ClashOverview' },
      children: [
        { path: 'overview', alias: '/clash/overview', name: 'ClashOverview', component: () => import('../views/clash/OverviewView.vue') },
        { path: 'lines', alias: '/proxies', name: 'Proxies', component: () => import('../views/clash/ProxiesView.vue') },
        { path: 'connections', alias: '/clash/connections', name: 'ClashConnections', component: () => import('../views/clash/ConnectionsView.vue') },
        { path: 'rules', alias: '/clash/rules', name: 'ClashRules', component: () => import('../views/clash/RulesView.vue') },
        { path: 'logs', alias: '/clash/logs', name: 'ClashLogs', component: () => import('../views/clash/LogsView.vue') },
        { path: 'settings', alias: '/clash/settings', name: 'ClashSettings', component: () => import('../views/clash/SettingsView.vue') },
        { path: 'settings/resources', alias: '/clash/settings/resources', name: 'ReiaResources', component: () => import('../views/clash/ResourcesView.vue') },
        { path: 'settings/storage', alias: '/clash/settings/storage', name: 'ReiaStorage', component: () => import('../views/clash/StorageView.vue') },
        { path: 'configuration', alias: '/clash/subscription', name: 'ReiaSubscription', component: () => import('../views/clash/SubscriptionView.vue') },
      ],
    },
  ],
}
