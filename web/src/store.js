// Application state, REST calls and the live feed connection.
// All prices and amounts from the server are integers in halalas.
import { reactive } from 'vue'
import { demoApi, startDemoFeed } from './demo'

// Demo build (VITE_DEMO=1): no server, the market is simulated in the browser.
export const DEMO = import.meta.env.VITE_DEMO === '1'

// Storage can be missing or blocked (private mode, embedded pages).
const saved = { get: (k) => { try { return localStorage.getItem(k) } catch { return null } },
  set: (k, v) => { try { v == null ? localStorage.removeItem(k) : localStorage.setItem(k, v) } catch { /* not kept */ } } }

export const state = reactive({
  token: (!DEMO && saved.get('token')) || '',
  user: null,
  balances: { cash: 0, reserved: 0 },
  market: { open: '10:00', close: '22:00', timezone: 'Asia/Riyadh' },
  accountSeq: 0, // goes up when the server says the account changed outside an order
  whalesPeriod: 'worth',
  gains: { winners: [], losers: [] },
  indexBase: 1000000, // what the general index reads at the listing prices, x 100
  companies: {}, // by symbol
  symbols: [],
  members: 0,
  home: { index_points: [], ranges: {}, threads: [], whales: [] },
  theme: saved.get('theme') === 'light' ? 'light' : 'dark',
  selected: '',
  book: { bids: [], asks: [], last: 0 },
  trades: [],
  orders: [],
  positions: [],
  myTrades: [],
  marketTrades: [],
  statement: [],
  netWorth: 0,
  news: [],
  chatRoom: 'general', // 'general' or 'symbol' (the selected company's room)
  chat: [],
  financing: null,
  pledges: null,
  ipos: [],
  whales: [],
  holders: { symbol: '', total_held: 0, holders: [] },
  connected: false,
  toasts: [],
  showAuth: false,
})

export const money = (h) =>
  h == null ? '—' : (h / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
export const qty = (n) => (n == null ? '—' : Number(n).toLocaleString('en-US'))
export const pct = (bps) => (bps == null ? '—' : (bps > 0 ? '+' : '') + (bps / 100).toFixed(2) + '%')

const REASONS = {
  insufficient_funds: 'الرصيد غير كافٍ',
  insufficient_shares: 'لا تملك هذه الكمية',
  outside_daily_limits: 'السعر خارج حدود التذبذب اليومية',
  market_closed: 'السوق مغلق الآن',
  bad_tick: 'السعر لا يطابق وحدة تغيّر السعر',
  bad_price: 'السعر غير صحيح',
  bad_quantity: 'الكمية غير صحيحة',
  halted: 'التداول موقوف على هذا السهم',
  self_trade_blocked: 'أُلغي الباقي: الطرف المقابل أمر لك',
  no_reference_price: 'لا يوجد سعر مرجعي لأمر السوق',
  unknown_order: 'الأمر غير موجود',
  not_open: 'الأمر ليس مفتوحًا',
  no_liquidity: 'لا توجد أوامر مقابلة في السوق الآن',
  fok_not_filled: 'الكمية كاملة غير متاحة، فلم يُنفَّذ شيء',
  unknown_user: 'الحساب غير مفعّل',
}
const STATUS = {
  open: 'دخل الأمر السوق', partial: 'نُفّذ جزء من الأمر', filled: 'نُفّذ الأمر كاملًا',
  cancelled: 'أُلغي الأمر', rejected: 'رُفض الأمر', expired: 'انتهت صلاحية الأمر',
}

// Notifications. A message that repeats while it is still on screen (a large
// order filling in many parts) is counted on the one notification instead of
// stacking, and at most three are shown at once.
let toastId = 0
const toastTimers = new Map()
function dropToast(id) {
  clearTimeout(toastTimers.get(id)); toastTimers.delete(id)
  const i = state.toasts.findIndex((t) => t.id === id)
  if (i >= 0) state.toasts.splice(i, 1)
}
export function toast(text, kind = 'info') {
  let t = state.toasts.find((x) => x.text === text && x.kind === kind)
  if (t) t.count++
  else {
    state.toasts.push({ id: ++toastId, text, kind, count: 1 })
    t = state.toasts.at(-1)
    while (state.toasts.length > 3) dropToast(state.toasts[0].id)
  }
  const id = t.id
  clearTimeout(toastTimers.get(id))
  toastTimers.set(id, setTimeout(() => dropToast(id), 4000))
}

// ---------------------------------------------------------------- REST

export async function api(method, path, body) {
  if (DEMO) return demoApi(method, path, body)
  const headers = { Accept: 'application/json' }
  if (body) headers['Content-Type'] = 'application/json'
  if (state.token) headers.Authorization = 'Bearer ' + state.token
  const res = await fetch('/api/v1' + path, { method, headers, body: body ? JSON.stringify(body) : undefined })
  const data = await res.json().catch(() => ({}))
  if (res.status === 401 && state.token) logout(false)
  if (!res.ok) {
    const first = data.errors ? Object.values(data.errors)[0][0] : data.message
    throw new Error(first || 'تعذّر تنفيذ الطلب')
  }
  return data
}

export async function loadMarket() {
  const data = await api('GET', '/market')
  state.market = data.market
  state.indexBase = data.index_base || 1000000
  state.members = data.members || 0
  for (const c of data.companies) {
    const old = state.companies[c.symbol]
    state.companies[c.symbol] = { ...c, dir: old?.dir || '', flash: old?.flash || 0 }
  }
  state.symbols = data.companies.map((c) => c.symbol)
  if (!state.selected && state.symbols.length) select(state.symbols[0])
}

export async function loadHome() {
  if (DEMO) return
  state.home = await api('GET', '/home')
}

export async function loadAccount() {
  if (!state.token) return
  const [p, o] = await Promise.all([api('GET', '/portfolio'), api('GET', '/orders?status=open')])
  state.balances = p.balances
  state.positions = p.positions
  state.netWorth = p.net_worth
  state.orders = o.orders
  loadFinancing().catch(() => {})
}

// Executions across the whole market. After the first load it asks only for
// trades newer than the newest one it has.
let loadingMarketTrades = false
export async function loadMarketTrades() {
  if (loadingMarketTrades) return
  loadingMarketTrades = true
  try {
    const after = state.marketTrades[0]?.id ?? 0
    const rows = (await api('GET', '/market-trades' + (after ? `?after=${after}` : ''))).trades
    if (rows.length) state.marketTrades = [...rows, ...state.marketTrades].slice(0, 300)
  } finally { loadingMarketTrades = false }
}

// Bank page: balances and the account statement.
export async function loadBank() {
  if (!state.token) return
  const data = await api('GET', '/bank')
  state.balances = data.balances
  state.statement = data.statement
}

// Upload a picture or an attachment for a forum post.
export async function uploadForumFile(file) {
  if (DEMO) throw new Error('رفع الملفات غير متاح في النسخة التجريبية')
  const form = new FormData()
  form.append('file', file)
  const res = await fetch('/api/v1/forum/uploads', {
    method: 'POST', headers: { Accept: 'application/json', Authorization: 'Bearer ' + state.token }, body: form })
  const data = await res.json().catch(() => ({}))
  if (!res.ok) {
    const first = data.errors ? Object.values(data.errors)[0][0] : data.message
    throw new Error(first || (res.status === 413 ? 'حجم الملف أكبر من المسموح' : 'تعذّر رفع الملف'))
  }
  return data
}

// Loans against pledged shares.
export async function loadPledges() {
  if (state.token) state.pledges = await api('GET', '/pledges')
}
export async function openPledge(symbol, qty, amount) {
  state.pledges = await api('POST', '/pledges', { symbol, qty, amount })
}
export async function repayPledge(id) {
  state.pledges = await api('POST', `/pledges/${id}/repay`)
}

// The trader's own executions.
export async function loadMyTrades() {
  if (!state.token) return
  state.myTrades = (await api('GET', '/trades')).trades
}

export async function loadSymbol(symbol) {
  const [d, t] = await Promise.all([
    api('GET', `/market/${symbol}/depth`),
    api('GET', `/market/${symbol}/trades?limit=40`),
  ])
  if (symbol !== state.selected) return
  state.book = { bids: d.bids, asks: d.asks, last: state.companies[symbol]?.last || 0 }
  state.trades = t.trades.map((x) => ({ price: x.price, qty: x.qty, side: x.taker_side, at: Date.parse(isoTime(x.executed_at)) }))
}

// ---------------------------------------------------------------- chat and forum

export const chatRoomName = () => (state.chatRoom === 'general' ? 'general' : state.selected)

export async function loadChat() {
  const room = chatRoomName()
  if (!room) return
  const data = await api('GET', '/chat/' + room)
  if (room !== chatRoomName()) return
  state.chat = data.messages.map((m) => ({ id: m.id, alias: m.alias, text: m.text }))
}

export function setChatRoom(kind) {
  const old = chatRoomName()
  state.chatRoom = kind
  const now = chatRoomName()
  if (old === now) return
  state.chat = []
  if (old) send({ op: 'unsub', ch: ['chat:' + old] })
  if (now) send({ op: 'sub', ch: ['chat:' + now] })
  loadChat().catch(() => {})
}

export async function sendChat(text) {
  if (!state.token) { state.showAuth = true; return }
  await api('POST', '/chat/' + chatRoomName(), { text })
}

export async function loadFinancing() {
  if (state.token) state.financing = await api('GET', '/financing')
}

export async function requestFinancing(amount) {
  state.financing = await api('POST', '/financing', { amount })
  await loadAccount()
}

export async function repayFinancing() {
  state.financing = await api('POST', '/financing/repay')
  await loadAccount()
}

export async function loadIpos() {
  state.ipos = (await api('GET', '/ipos')).ipos
}

export async function subscribeIpo(id, qty) {
  await api('POST', `/ipos/${id}/subscribe`, { qty })
  await Promise.all([loadIpos(), loadAccount()])
}

export async function loadNews() {
  state.news = (await api('GET', '/news')).news
}

// period: 'worth' ranks by net worth; day, week, month, quarter and year rank by what was earned.
export async function loadWhales(period = state.whalesPeriod) {
  const data = await api('GET', '/leaderboard' + (period === 'worth' ? '' : '?period=' + period))
  if (period !== state.whalesPeriod) return
  if (period === 'worth') state.whales = data.traders
  else state.gains = { winners: data.winners, losers: data.losers }
}

export async function loadHolders(symbol, limit = 10) {
  const data = await api('GET', `/market/${symbol}/holders?limit=${limit}`)
  if (symbol === state.selected) state.holders = data
}

// PostgreSQL prints "2026-11-20 01:17:00+03"; browsers want "2026-11-20T01:17:00+03:00".
export const isoTime = (s) => String(s).replace(' ', 'T').replace(/([+-]\d\d)$/, '$1:00')

export function select(symbol) {
  if (symbol === state.selected) return
  const old = state.selected
  state.selected = symbol
  state.book = { bids: [], asks: [], last: 0 }
  state.trades = []
  const mine = state.chatRoom === 'symbol'
  if (old) send({ op: 'unsub', ch: ['book:' + old, 'trades:' + old].concat(mine ? ['chat:' + old] : []) })
  send({ op: 'sub', ch: ['book:' + symbol, 'trades:' + symbol].concat(mine ? ['chat:' + symbol] : []) })
  if (mine) { state.chat = []; loadChat().catch(() => {}) }
  loadSymbol(symbol).catch(() => {})
}

export async function authenticate(mode, form) {
  const data = await api('POST', mode === 'register' ? '/register' : '/login', form)
  state.token = data.token
  state.user = data.user
  state.balances = data.user.balances
  if (!DEMO) saved.set('token', data.token)
  state.showAuth = false
  send({ op: 'auth', token: state.token })
  await loadAccount()
}

export function logout(callServer = true) {
  if (callServer && state.token) api('POST', '/logout').catch(() => {})
  state.token = ''
  state.user = null
  state.orders = []
  state.positions = []
  state.myTrades = []
  state.statement = []
  state.financing = null
  state.pledges = null
  saved.set('token', null)
  if (ws) ws.close() // reconnects as a guest, dropping the private channel
}

export async function restoreSession() {
  if (!state.token) return
  try {
    const data = await api('GET', '/me')
    state.user = data.user
    state.balances = data.user.balances
    await loadAccount()
  } catch { /* token expired: api() already logged out */ }
}

// crypto.randomUUID exists only on https pages. getRandomValues works on
// plain http too, so the site also runs on a bare IP address.
function uuid() {
  if (crypto.randomUUID) return crypto.randomUUID()
  const b = crypto.getRandomValues(new Uint8Array(16))
  b[6] = (b[6] & 0x0f) | 0x40
  b[8] = (b[8] & 0x3f) | 0x80
  const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('')
  return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`
}

export async function placeOrder(order) {
  if (!state.token) { state.showAuth = true; return }
  const key = uuid()
  await api('POST', '/orders', { ...order, key })
}

export async function changeOrder(id, price, qty) {
  await api('PUT', '/orders/' + id, { price, qty })
}

export async function cancelOrder(id) {
  await api('DELETE', '/orders/' + id)
}

// ---------------------------------------------------------------- live feed

let ws = null
let retry = 0
let refreshTimer = null
const tradeListeners = new Set()
export const onTrade = (fn) => { tradeListeners.add(fn); return () => tradeListeners.delete(fn) }

function send(msg) {
  if (ws && ws.readyState === WebSocket.OPEN) ws.send(JSON.stringify(msg))
}

export function connect() {
  if (DEMO) {
    state.connected = true
    startDemoFeed({ ticker: onTicker, book: onBook, trade: onTradeMsg, order: onOrder, chat: onChat }, () => state.selected)
    return
  }
  const url = (location.protocol === 'https:' ? 'wss://' : 'ws://') + location.host + '/ws'
  ws = new WebSocket(url)
  ws.onopen = () => {
    const wasDown = retry > 0
    retry = 0
    state.connected = true
    if (state.token) send({ op: 'auth', token: state.token })
    const ch = ['ticker']
    if (state.selected) ch.push('book:' + state.selected, 'trades:' + state.selected)
    if (chatRoomName()) ch.push('chat:' + chatRoomName())
    send({ op: 'sub', ch })
    // After a drop, reload the snapshots: ticks sent while offline are gone.
    if (wasDown) { loadMarket().catch(() => {}); loadAccount().catch(() => {}); if (state.selected) loadSymbol(state.selected).catch(() => {}) }
  }
  ws.onclose = () => {
    state.connected = false
    retry++
    setTimeout(connect, Math.min(500 * 2 ** Math.min(retry, 5), 10000))
  }
  ws.onerror = () => ws.close()
  ws.onmessage = (e) => {
    const m = JSON.parse(e.data)
    if (!m.ch) return
    if (m.ch === 'ticker') return onTicker(m.data)
    if (m.ch.startsWith('book:')) return onBook(m.data)
    if (m.ch.startsWith('trades:')) return onTradeMsg(m.data)
    if (m.ch.startsWith('user:')) return m.data.account ? onAccount() : onOrder(m.data)
    if (m.ch.startsWith('chat:')) return onChat(m.ch.slice(5), m.data)
  }
}

function onTicker(ticks) {
  for (const t of ticks) {
    const c = state.companies[t.symbol]
    if (!c) continue
    if (t.last !== c.last) {
      c.dir = t.last > c.last ? 'up' : 'down'
      c.flash++ // changing the key restarts the CSS flash animation
    }
    c.last = t.last
    c.volume += t.qty
    // Close enough between two snapshots: a tick can carry several trades.
    c.value = (c.value || 0) + t.qty * t.last
    c.trades = (c.trades || 0) + 1
    if (c.prev_close) {
      c.change = c.last - c.prev_close
      c.change_bps = Math.trunc((c.change * 10000) / c.prev_close)
    }
  }
}

function onBook(b) {
  if (b.symbol !== state.selected) return
  state.book = { bids: b.bids, asks: b.asks, last: b.last }
}

function onTradeMsg(t) {
  if (t.symbol !== state.selected) return
  state.trades.unshift({ price: t.price, qty: t.qty, side: t.taker_side, at: t.at })
  if (state.trades.length > 60) state.trades.length = 60
  tradeListeners.forEach((fn) => fn(t))
}

function onChat(room, m) {
  if (room !== chatRoomName()) return
  if (m.deleted) {
    const i = state.chat.findIndex((x) => x.id === m.id)
    if (i >= 0) state.chat.splice(i, 1)
    return
  }
  if (state.chat.some((x) => x.id === m.id)) return
  state.chat.push({ id: m.id, alias: m.alias, text: m.text })
  if (state.chat.length > 150) state.chat.splice(0, state.chat.length - 150)
}

// Money or holdings changed without an order (a deposit, an allocation, a loan).
let accountTimer = null
function onAccount() {
  clearTimeout(accountTimer) // cash and shares often change together: reload once
  accountTimer = setTimeout(() => { state.accountSeq++ }, 150)
}

function onOrder(o) {
  const why = o.reason && REASONS[o.reason]
  const text = (STATUS[o.status] || o.status) + (why ? ' — ' + why : '')
  toast(text, o.status === 'rejected' ? 'bad' : o.status === 'filled' || o.status === 'partial' ? 'good' : 'info')
  clearTimeout(refreshTimer) // many fills can arrive together: refresh once
  refreshTimer = setTimeout(() => loadAccount().catch(() => {}), 150)
}

// ---- look: dark (default) or light. Kept in this browser.
export function applyTheme() {
  document.documentElement.dataset.theme = state.theme
}
export function toggleTheme() {
  state.theme = state.theme === 'light' ? 'dark' : 'light'
  saved.set('theme', state.theme)
  applyTheme()
}
// Chart libraries take colours as values, not CSS variables: read them here.
export function themeColors() {
  const css = getComputedStyle(document.documentElement)
  const v = (name) => css.getPropertyValue(name).trim()
  return { up: v('--up'), down: v('--down'), text: v('--muted'), grid: v('--grid'), axis: v('--axis'), tag: v('--line2') }
}
applyTheme()
