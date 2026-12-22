<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import AdminPanel from './AdminPanel.vue'
import BankPage from './BankPage.vue'
import CompanyPage from './CompanyPage.vue'
import ForumPage from './ForumPage.vue'
import AssembliesPage from './AssembliesPage.vue'
import AuthModal from './AuthModal.vue'
import ChartPanel from './ChartPanel.vue'
import { nearestTicks, tickFor } from './ticks'
import {
  cancelOrder, changeOrder, connect, loadAccount, loadHolders, loadMyTrades, loadMarketTrades, loadBank, loadPledges, loadIpos, loadMarket, loadNews, loadWhales, logout, money, pct, placeOrder, qty,
  loadChat, restoreSession, select, sendChat, setChatRoom,
  state, subscribeIpo, toast, api, isoTime, DEMO, toggleTheme,
} from './store'

const rows = computed(() => state.symbols.map((s) => state.companies[s]))
// The market list, narrowed by what is typed in its search box.
const find = ref('')
const listed = computed(() => {
  const q = find.value.trim()
  return q ? rows.value.filter((c) => c && (c.name.includes(q) || c.symbol.includes(q))) : rows.value
})
const current = computed(() => state.companies[state.selected] || null)

// The index moves with every tick: free float x last price over free float x
// listing price, base 10,000. Same formula as the API's first snapshot.
const index = computed(() => {
  let now = 0, prev = 0, base = 0
  for (const c of rows.value) {
    if (!c || c.status !== 'trading' || !c.free_float) continue
    now += c.free_float * c.last; prev += c.free_float * (c.prev_close ?? c.last); base += c.free_float * c.base_price
  }
  return base ? { value: (now / base) * (state.indexBase / 100), change: prev ? ((now - prev) / prev) * 100 : 0 } : null
})
const big = (h) => {
  if (h == null) return '—'
  const sar = h / 100
  return sar >= 1e9 ? (sar / 1e9).toFixed(2) + ' مليار' : sar >= 1e6 ? (sar / 1e6).toFixed(2) + ' مليون' : money(h)
}
const ratio = (x) => (x == null ? '—' : (x / 100).toFixed(2))
const WHALE_TABS = [['worth', 'الأغنى'], ['day', 'رابحو اليوم'], ['week', 'الأسبوع'], ['month', 'الشهر'], ['quarter', 'ربع السنة'], ['year', 'السنة']]
function whalesTab(id) {
  state.whalesPeriod = id
  loadWhales().catch(() => {})
}
const isAdmin = computed(() => state.user?.role === 'admin')

// ---- pages. A visitor sees the market and the public pages only: trading,
// the portfolio and financing appear after signing in.
const page = ref('home')
const menu = computed(() => [
  { title: 'السوق', items: [
    { id: 'home', label: 'الرئيسية' },
    { id: 'market', label: 'شاشة السوق' },
    { id: 'companies', label: 'الشركات' },
    { id: 'alltrades', label: 'صفقات السوق' },
    { id: 'holders', label: 'ملاك الأسهم' },
    { id: 'ipos', label: 'الاكتتابات' },
    { id: 'assemblies', label: 'الجمعيات العامة' }] },
  ...(state.user ? [{ title: 'حسابي', items: [
    { id: 'portfolio', label: 'محفظتي' },
    { id: 'orders', label: 'أوامري' },
    { id: 'mytrades', label: 'صفقاتي' },
    { id: 'bank', label: 'البنك' }] }] : []),
  { title: 'المجتمع', items: [
    { id: 'whales', label: 'الهوامير' },
    { id: 'forum', label: 'المنتدى' }] },
  ...(isAdmin.value ? [{ title: 'الإدارة', items: [{ id: 'admin', label: 'لوحة الإدارة' }] }] : []),
])
const pages = computed(() => menu.value.flatMap((g) => g.items))
watch(pages, (list) => { if (!list.some((p) => p.id === page.value)) page.value = 'home' })

// ---- home page: the market at a glance. Everything here is worked out from
// the live company list, so it moves with the feed; the day's totals are
// re-read every half minute while the page is open.
const traded = computed(() => rows.value.filter((c) => c && c.status === 'trading' && c.last != null))
const top = (list, key, dir) => [...list].sort((a, b) => dir * ((b[key] || 0) - (a[key] || 0))).slice(0, 10)
const home = computed(() => {
  const moved = traded.value.filter((c) => c.change_bps != null)
  const dealt = traded.value.filter((c) => c.volume > 0)
  return {
    up: top(moved.filter((c) => c.change_bps > 0), 'change_bps', 1),
    down: top(moved.filter((c) => c.change_bps < 0), 'change_bps', -1),
    value: top(dealt, 'value', 1),
    volume: top(dealt, 'volume', 1),
    totals: traded.value.reduce((t, c) => ({ volume: t.volume + (c.volume || 0), value: t.value + (c.value || 0), trades: t.trades + (c.trades || 0) }),
      { volume: 0, value: 0, trades: 0 }),
    rising: moved.filter((c) => c.change_bps > 0).length,
    falling: moved.filter((c) => c.change_bps < 0).length,
  }
})
const sectors = computed(() => {
  const by = {}
  for (const c of traded.value) {
    if (!c.sector || !c.free_float) continue
    const s = (by[c.sector] ||= { name: c.sector, now: 0, prev: 0, count: 0 })
    s.now += c.free_float * c.last; s.prev += c.free_float * (c.prev_close ?? c.last); s.count++
  }
  return Object.values(by).map((s) => ({ ...s, change: s.prev ? ((s.now - s.prev) / s.prev) * 100 : 0 })).sort((a, b) => b.change - a.change)
})
setInterval(() => { if (page.value === 'home' && !document.hidden) loadMarket().catch(() => {}) }, 30000)
// Elsewhere a slow re-read is enough: it picks up what no trade announces, such as
// a reference price changed by a bonus issue or a company halted or listed.
setInterval(() => { if (page.value !== 'home' && !document.hidden) loadMarket().catch(() => {}) }, 120000)
function show(symbol) { select(symbol); page.value = 'market' }
// Panel under the chart on the market page: my open orders or the top holders.
const tab = ref('holders')
watch(() => state.user, (u) => { tab.value = u ? 'orders' : 'holders' })

// ---- market clock (Riyadh time)
const now = ref(Date.now())
setInterval(() => (now.value = Date.now()), 15000)
const marketOpen = computed(() => {
  const hm = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: state.market.timezone })
    .format(now.value)
  return hm >= state.market.open && hm < state.market.close
})

// ---- order ticket
const ticket = reactive({ side: 'buy', kind: 'limit', price: '', qty: 100, tif: 'day', days: 1 })
const choices = ref(null) // the two valid prices offered when the typed price is between steps
const busy = ref(false)
watch(() => state.selected, () => { ticket.price = current.value ? (current.value.last / 100).toFixed(2) : '' })
watch(current, (c) => { if (c && ticket.price === '') ticket.price = (c.last / 100).toFixed(2) })

const priceHalalas = computed(() => Math.round(Number(ticket.price) * 100))
// The price step depends on the price itself (0.01 below 25, 0.02 from 25, ...).
const tick = computed(() => tickFor(priceHalalas.value || current.value?.last || 0) / 100)
watch(() => [ticket.price, ticket.kind], () => { choices.value = null })
function choose(price) { ticket.price = (price / 100).toFixed(2); choices.value = null }
const estimate = computed(() => {
  const p = ticket.kind === 'market' ? (current.value?.last || 0) : priceHalalas.value
  return p * Number(ticket.qty || 0)
})

function pick(price, side) {
  ticket.kind = 'limit'
  if (!state.user) return
  ticket.price = (price / 100).toFixed(2)
  if (side) ticket.side = side
}

async function submit() {
  if (!state.token) { state.showAuth = true; return }
  busy.value = true
  try {
    const order = { symbol: state.selected, side: ticket.side, kind: ticket.kind, qty: Number(ticket.qty), tif: ticket.tif }
    if (ticket.tif === 'day' && ticket.days > 1) order.days = Number(ticket.days)
    if (ticket.kind === 'limit') {
      // A price between two steps is not guessed: the trader picks one.
      const [down, up] = nearestTicks(priceHalalas.value)
      if (down !== up) { choices.value = [down, up]; return }
      order.price = priceHalalas.value
    }
    await placeOrder(order)
  } catch (e) {
    toast(e.message, 'bad')
  } finally {
    busy.value = false
  }
}

async function cancel(id) {
  try { await cancelOrder(id) } catch (e) { toast(e.message, 'bad') }
}
// Changing a waiting order: its row turns into two inputs until saved or left.
const edit = reactive({ id: null, price: '', qty: '' })
function startEdit(o) { Object.assign(edit, { id: o.id, price: (o.price / 100).toFixed(2), qty: o.qty - o.filled_qty }) }
async function saveEdit() {
  const price = Math.round(Number(edit.price) * 100)
  const [down, up] = nearestTicks(price)
  if (down !== up) { toast(`السعر بين خطوتين. أقرب سعرين مسموحين: ${money(down)} و ${money(up)}`, 'bad'); return }
  try {
    await changeOrder(edit.id, price, Number(edit.qty))
    edit.id = null
    toast('أُرسل التعديل: يُلغى الأمر القديم ويدخل الجديد في آخر الطابور عند سعره', 'good')
  } catch (e) { toast(e.message, 'bad') }
}
const validUntil = (o) => (o.tif === 'gtc' ? (o.expires_on ? 'حتى ' + o.expires_on : 'حتى الإلغاء') : 'اليوم')

// ---- depth bars: widths relative to the largest level on screen
const maxDepth = computed(() => Math.max(1, ...state.book.bids.map((l) => l.qty), ...state.book.asks.map((l) => l.qty)))
const asksTopDown = computed(() => [...state.book.asks].reverse())
const stamp = (s) => new Date(Date.parse(isoTime(s))).toLocaleString('en-GB', {
  timeZone: state.market.timezone, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' })
const time = (ms) => new Date(ms).toLocaleTimeString('en-GB', { timeZone: state.market.timezone })


// ---- news, whales and top holders: refreshed on a slow timer while visible
let accountTick = 0
// now = true when the member just changed page, tab or share; false on the timer.
function refreshTab(now = false) {
  // Allocations and refunds change the account without any order event, so
  // the account tabs reload on their own too.
  const on = page.value
  // Fills and cancels reload the account through the live feed as they happen;
  // this slower reload only catches changes made without an order (allocations, refunds).
  if (state.token && ['market', 'portfolio', 'orders', 'ipos', 'bank'].includes(on) && (now || ++accountTick % 3 === 0)) loadAccount().catch(() => {})
  if (on === 'mytrades') loadMyTrades().catch(() => {})
  if (on === 'bank') loadBank().catch(() => {})
  // Loans against pledged shares: always on the bank page, elsewhere only while there is one to watch.
  if (state.token && (on === 'bank' || state.pledges === null || state.pledges.loans.length)) loadPledges().catch(() => {})
  if (on === 'alltrades') loadMarketTrades().catch(() => {})
  if (on === 'whales') loadWhales().catch(() => {})
  if (on === 'ipos') {
    loadIpos().catch(() => {})
    // A listed IPO adds a company to the market: pick it up.
    if (state.ipos.some((i) => i.status === 'listed' && !state.companies[i.symbol])) loadMarket().catch(() => {})
  }
  if (on === 'market' && tab.value === 'holders' && state.selected) loadHolders(state.selected).catch(() => {})
  if (on === 'holders' && state.selected) loadHolders(state.selected, 100).catch(() => {})
}
watch([page, tab, () => state.accountSeq], () => refreshTab(true))
// Another share: only what belongs to the share reloads, never the account.
watch(() => state.selected, () => {
  const on = page.value
  if (on === 'market' && tab.value === 'holders' && state.selected) loadHolders(state.selected).catch(() => {})
  if (on === 'holders' && state.selected) loadHolders(state.selected, 100).catch(() => {})
})
setInterval(() => refreshTab(), 10000)
// The market-wide trades page follows the market closely while it is open.
setInterval(() => { if (page.value === 'alltrades') loadMarketTrades().catch(() => {}) }, 2000)

// ---- my trades: totals over the listed executions
const tradeTotals = computed(() => {
  const t = { buy: 0, sell: 0, commission: 0 }
  for (const x of state.myTrades) { t[x.side] += x.value; t.commission += x.commission }
  return t
})
setInterval(() => loadNews().catch(() => {}), 30000)
// ---- chat
const side = ref('tape') // bottom-left panel: 'tape' or 'chat'
const chatText = ref('')
const chatBox = ref(null)
watch(() => state.chat.length, async () => { await nextTick(); if (chatBox.value) chatBox.value.scrollTop = chatBox.value.scrollHeight })
async function say() {
  const text = chatText.value.trim()
  if (!text) return
  try { await sendChat(text); if (state.token) chatText.value = '' } catch (e) { toast(e.message, 'bad') }
}

const fin = computed(() => state.financing)
const pledgeWarned = computed(() => state.pledges?.loans.some((l) => l.warned))
const ipoQty = reactive({})
async function subscribe(ipo) {
  if (!state.token) { state.showAuth = true; return }
  try {
    await subscribeIpo(ipo.id, Number(ipoQty[ipo.id] || ipo.min_qty))
    toast('تم الاكتتاب وحُجز المبلغ', 'good')
  } catch (e) { toast(e.message, 'bad') }
}
const latestNews = computed(() => state.news.slice(0, 6))

onMounted(async () => {
  loadNews().catch(() => {})
  loadChat().catch(() => {})
  connect()
  try { await loadMarket() } catch (e) { toast(e.message, 'bad') }
  restoreSession()
})
</script>

<template>
  <header class="top">
    <div class="brand">تداول الافتراضي <span class="note">{{ DEMO ? 'نسخة تجريبية داخل المتصفح: السوق محاكاة والبيانات تُمسح عند إعادة التحميل' : 'أسعار افتراضية لا تمثل السوق الحقيقي' }}</span></div>
    <div class="status">
      <span v-if="index" class="idx">المؤشر العام <b class="num">{{ index.value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</b>
        <span class="num" :class="index.change > 0 ? 'up' : index.change < 0 ? 'down' : ''">{{ (index.change > 0 ? '+' : '') + index.change.toFixed(2) }}%</span></span>
      <span class="pill" :class="marketOpen ? 'good' : 'bad'">
        {{ marketOpen ? 'السوق مفتوح' : 'السوق مغلق' }} · {{ state.market.open }}–{{ state.market.close }}
      </span>
      <button class="ghost themebtn" :title="state.theme === 'light' ? 'التبديل إلى المظهر الداكن' : 'التبديل إلى المظهر الفاتح'" @click="toggleTheme()">{{ state.theme === 'light' ? 'داكن' : 'فاتح' }}</button>
      <span class="pill" :class="state.connected ? 'good' : 'bad'">{{ state.connected ? 'بث مباشر' : 'يعيد الاتصال…' }}</span>
      <template v-if="state.user">
        <span class="cash">النقد <b class="num">{{ money(state.balances.cash) }}</b></span>
        <span class="alias">{{ state.user.alias }}</span>
        <button class="ghost" @click="logout()">خروج</button>
      </template>
      <button v-else class="primary small" @click="state.showAuth = true">دخول / تسجيل</button>
    </div>
  </header>
  <div class="shell">
  <nav class="menu">
    <div v-for="g in menu" :key="g.title" class="group">
      <h3>{{ g.title }}</h3>
      <button v-for="p in g.items" :key="p.id" :class="{ on: page === p.id }" @click="page = p.id">{{ p.label }}</button>
    </div>
    <!-- The chart library's licence asks for this credit when its logo is hidden. -->
    <a class="credit" href="https://www.tradingview.com/" target="_blank" rel="noopener" dir="ltr">Charts: TradingView</a>
  </nav>
  <div class="content">

  <div v-if="latestNews.length && page === 'market'" class="newsbar">
    <b>الأخبار</b>
    <button v-for="n in latestNews" :key="n.id" class="newsitem" :title="n.body" @click="n.symbol && show(n.symbol)">
      <span v-if="n.name" class="muted">{{ n.name }}:</span> {{ n.title }}
    </button>
  </div>
  <div v-if="fin?.financing?.margin_called || fin?.financing?.status === 'liquidating'" class="marginbar">
    {{ fin.financing.status === 'liquidating' ? 'هامشك نزل تحت حد التسييل: تُباع أسهمك الآن لسداد التمويل.'
      : 'تنبيه هامش: قيمة محفظتك اقتربت من حد التسييل. سدّد التمويل أو خفّف مراكزك.' }}
  </div>
  <div v-if="pledgeWarned" class="marginbar">
    تنبيه تغطية: قيمة أسهمك المرهونة نزلت. سدّد القرض من صفحة البنك قبل أن ينفّذ البنك الرهن.
  </div>
  <AdminPanel v-if="page === 'admin' && isAdmin" />
  <CompanyPage v-else-if="page === 'companies'" @trade="show" />
  <ForumPage v-else-if="page === 'forum'" />
  <main v-else-if="page === 'home'" class="page home">
    <div class="homecols">
      <div class="homemain">
        <section v-for="[key, title, col] in [['up', 'الأكثر ارتفاعاً', 'pct'], ['down', 'الأكثر انخفاضاً', 'pct'], ['value', 'الأكثر نشاطاً بالقيمة', 'value'], ['volume', 'الأكثر نشاطاً بالكمية', 'volume']]"
          :key="key" class="panel box">
          <h2>{{ title }}</h2>
          <table>
            <thead><tr><th>#</th><th>الشركة</th><th>آخر سعر</th><th v-if="col === 'pct'">التغير</th><th>{{ col === 'pct' ? 'التغير %' : col === 'value' ? 'قيمة التداول' : 'الكمية المتداولة' }}</th></tr></thead>
            <tbody>
              <tr v-for="(c, i) in home[key]" :key="c.symbol" @click="show(c.symbol)">
                <td class="muted">{{ i + 1 }}</td>
                <td><b>{{ c.name }}</b> <small class="muted num">{{ c.symbol }}</small></td>
                <td class="num">{{ money(c.last) }}</td>
                <td v-if="col === 'pct'" class="num" :class="c.change > 0 ? 'up' : 'down'">{{ (c.change > 0 ? '+' : '') + money(c.change) }}</td>
                <td v-if="col === 'pct'" class="num" :class="c.change_bps > 0 ? 'up' : 'down'">{{ pct(c.change_bps) }}</td>
                <td v-else-if="col === 'value'" class="num">{{ big(c.value) }}</td>
                <td v-else class="num">{{ qty(c.volume) }}</td>
              </tr>
              <tr v-if="!home[key].length"><td colspan="5" class="muted empty">{{ col === 'pct' ? 'لا توجد شركات في هذه القائمة الآن' : 'لا توجد صفقات اليوم بعد' }}</td></tr>
            </tbody>
          </table>
        </section>
      </div>
      <aside class="homeside">
        <section class="panel box">
          <h2>معلومات السوق</h2>
          <dl class="facts">
            <dt>حالة السوق</dt><dd :class="marketOpen ? 'up' : 'down'">{{ marketOpen ? 'مفتوح' : 'مغلق' }}</dd>
            <template v-if="index">
              <dt>المؤشر العام</dt><dd class="num">{{ index.value.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) }}</dd>
              <dt>التغير</dt><dd class="num" :class="index.change > 0 ? 'up' : index.change < 0 ? 'down' : ''">{{ (index.change > 0 ? '+' : '') + index.change.toFixed(2) }}%</dd>
            </template>
            <dt>قيمة التداول</dt><dd class="num">{{ big(home.totals.value) }}</dd>
            <dt>الكمية المتداولة</dt><dd class="num">{{ qty(home.totals.volume) }}</dd>
            <dt>عدد الصفقات</dt><dd class="num">{{ qty(home.totals.trades) }}</dd>
            <dt>شركات مرتفعة</dt><dd class="num up">{{ home.rising }}</dd>
            <dt>شركات منخفضة</dt><dd class="num down">{{ home.falling }}</dd>
          </dl>
        </section>
        <section v-if="sectors.length" class="panel box">
          <h2>القطاعات</h2>
          <table>
            <tbody>
              <tr v-for="s in sectors" :key="s.name">
                <td>{{ s.name }} <small class="muted num">{{ s.count }}</small></td>
                <td class="num" :class="s.change > 0 ? 'up' : s.change < 0 ? 'down' : ''">{{ (s.change > 0 ? '+' : '') + s.change.toFixed(2) }}%</td>
              </tr>
            </tbody>
          </table>
        </section>
        <section class="panel box">
          <h2>إحصائيات الموقع</h2>
          <dl class="facts">
            <dt>عدد الشركات</dt><dd class="num">{{ rows.length }}</dd>
            <dt>المتداولون المسجلون</dt><dd class="num">{{ qty(state.members) }}</dd>
          </dl>
        </section>
        <section v-if="latestNews.length" class="panel box">
          <h2>آخر الأخبار</h2>
          <ul class="homenews">
            <li v-for="n in latestNews" :key="n.id" @click="n.symbol && show(n.symbol)"><span v-if="n.name" class="muted">{{ n.name }}:</span> {{ n.title }}</li>
          </ul>
        </section>
      </aside>
    </div>
  </main>
  <main v-else-if="page === 'market'" class="grid">
    <!-- watchlist -->
    <section class="panel list">
      <input v-if="rows.length > 12" v-model="find" class="find" placeholder="ابحث باسم الشركة أو الرمز" />
      <table>
        <thead><tr><th>السهم</th><th>آخر سعر</th><th>التغير</th><th class="hide-s">الحجم</th></tr></thead>
        <tbody>
          <tr v-for="c in listed" :key="c.symbol" :class="{ sel: c.symbol === state.selected }" @click="select(c.symbol)">
            <td><b>{{ c.name }}</b><small class="num">{{ c.symbol }}</small></td>
            <td class="num"><span :key="c.flash" class="px" :class="[c.flash ? 'flash-' + c.dir : '', c.change > 0 ? 'up' : c.change < 0 ? 'down' : '']">
              {{ money(c.last) }}<i v-if="c.dir" class="arrow">{{ c.dir === 'up' ? '▲' : '▼' }}</i></span></td>
            <td class="num" :class="c.change > 0 ? 'up' : c.change < 0 ? 'down' : ''">{{ pct(c.change_bps) }}</td>
            <td class="num hide-s muted">{{ qty(c.volume) }}</td>
          </tr>
        </tbody>
      </table>
    </section>

    <!-- chart -->
    <section class="panel main">
      <div v-if="current" class="headline">
        <h1>{{ current.name }} <small class="num">{{ current.symbol }}</small></h1>
        <span :key="current.flash" class="big num" :class="[current.flash ? 'flash-' + current.dir : '', current.change > 0 ? 'up' : current.change < 0 ? 'down' : '']">{{ money(current.last) }}</span>
        <span class="num" :class="current.change > 0 ? 'up' : current.change < 0 ? 'down' : ''">{{ money(current.change) }} ({{ pct(current.change_bps) }})</span>
        <span class="muted limits">الحدود <span class="num">{{ money(current.low_limit) }} – {{ money(current.high_limit) }}</span></span>
      </div>
      <div v-if="current?.issued_shares" class="facts">
        <span>القيمة السوقية <b>{{ big(current.issued_shares * current.last) }}</b></span>
        <span>الأسهم المصدرة <b class="num">{{ qty(current.issued_shares) }}</b></span>
        <span>الأسهم الحرة <b class="num">{{ qty(current.free_float) }}</b></span>
        <span>القيمة الاسمية <b class="num">{{ money(current.par_value) }}</b></span>
        <span>القيمة الدفترية <b class="num">{{ money(current.book_value) }}</b></span>
        <span>ربحية السهم <b class="num">{{ money(current.eps) }}</b></span>
        <span>مكرر الأرباح <b class="num">{{ current.eps > 0 ? (current.last / current.eps).toFixed(2) : '—' }}</b></span>
        <span>مضاعف القيمة الدفترية <b class="num">{{ current.book_value > 0 ? (current.last / current.book_value).toFixed(2) : '—' }}</b></span>
      </div>
      <ChartPanel @pick="(p) => pick(p)" />
    </section>

    <!-- depth + ticket -->
    <section class="panel side">
      <h2>عمق السوق <small v-if="state.user">اضغط على السعر للتداول</small></h2>
      <div class="depth">
        <div class="dhead"><span>السعر</span><span>الكمية</span><span>أوامر</span></div>
        <div v-for="l in asksTopDown" :key="'a' + l.price" class="lvl ask" @click="pick(l.price, 'buy')">
          <i :style="{ width: (l.qty / maxDepth) * 100 + '%' }"></i>
          <span class="num down">{{ money(l.price) }}</span><span class="num">{{ qty(l.qty) }}</span><span class="num muted">{{ l.orders }}</span>
        </div>
        <div class="mid num">{{ money(state.book.last || current?.last) }}</div>
        <div v-for="l in state.book.bids" :key="'b' + l.price" class="lvl bid" @click="pick(l.price, 'sell')">
          <i :style="{ width: (l.qty / maxDepth) * 100 + '%' }"></i>
          <span class="num up">{{ money(l.price) }}</span><span class="num">{{ qty(l.qty) }}</span><span class="num muted">{{ l.orders }}</span>
        </div>
        <p v-if="!state.book.bids.length && !state.book.asks.length" class="empty">لا توجد أوامر في الدفتر</p>
      </div>

      <div v-if="!state.user" class="gate">
        <b>الشراء والبيع بعد تسجيل الدخول</b>
        <span>سجّل الدخول أو أنشئ حسابًا لتتداول برصيدك الافتراضي.</span>
        <button class="primary" @click="state.showAuth = true">دخول / تسجيل</button>
      </div>
      <form v-else class="ticket" @submit.prevent="submit">
        <div class="seg">
          <button type="button" class="buy" :class="{ on: ticket.side === 'buy' }" @click="ticket.side = 'buy'">شراء</button>
          <button type="button" class="sell" :class="{ on: ticket.side === 'sell' }" @click="ticket.side = 'sell'">بيع</button>
        </div>
        <div class="seg thin">
          <button type="button" :class="{ on: ticket.kind === 'limit' }" @click="ticket.kind = 'limit'">محدد</button>
          <button type="button" :class="{ on: ticket.kind === 'market' }" @click="ticket.kind = 'market'">سوق</button>
        </div>
        <label v-if="ticket.kind === 'limit'">السعر (ريال)
          <input v-model="ticket.price" type="number" min="0.01" step="0.01" required dir="ltr" />
          <small class="hint">خطوة السعر عند هذا المستوى {{ tick.toFixed(2) }}</small>
        </label>
        <div v-if="choices" class="choices">
          <span>السعر {{ ticket.price }} بين خطوتين. اختر أقرب سعر مسموح:</span>
          <button type="button" @click="choose(choices[0])"><b class="num">{{ money(choices[0]) }}</b></button>
          <button type="button" @click="choose(choices[1])"><b class="num">{{ money(choices[1]) }}</b></button>
        </div>
        <p v-if="ticket.kind === 'market'" class="hint">ينفَّذ من أفضل سعر متاح وحتى 5 خطوات سعرية منه. ما يبقى يتحول إلى أمر محدد عند آخر سعر تنفيذ.</p>
        <label>الكمية<input v-model="ticket.qty" type="number" min="1" step="1" required dir="ltr" /></label>
        <label>عند عدم توفر الكمية كاملة
          <select v-model="ticket.tif">
            <option value="day">يبقى الباقي في السوق</option>
            <option value="ioc">نفّذ المتاح وألغِ الباقي</option>
            <option value="fok">نفّذ كامل الكمية أو ألغِ الكل</option>
          </select>
        </label>
        <label v-if="ticket.tif === 'day'">صلاحية الأمر
          <span class="validity">
            <select :value="ticket.days > 1 ? 'many' : 'one'" @change="ticket.days = $event.target.value === 'many' ? 5 : 1">
              <option value="one">يوم واحد</option>
              <option value="many">عدة أيام</option>
            </select>
            <input v-if="ticket.days > 1" v-model.number="ticket.days" type="number" min="2" max="30" step="1" dir="ltr" title="عدد الأيام، من 2 إلى 30" />
          </span>
        </label>
        <div class="est">القيمة التقديرية <b class="num">{{ money(estimate) }}</b></div>
        <button class="go" :class="ticket.side" :disabled="busy || !state.selected">
          {{ ticket.side === 'buy' ? 'شراء' : 'بيع' }} {{ current?.name }}
        </button>
      </form>
    </section>

    <!-- tape and chat -->
    <section class="panel tape">
      <div class="tabs">
        <button :class="{ on: side === 'tape' }" @click="side = 'tape'">الصفقات</button>
        <button :class="{ on: side === 'chat' }" @click="side = 'chat'">الشات</button>
        <template v-if="side === 'chat'">
          <button class="room" :class="{ on: state.chatRoom === 'general' }" @click="setChatRoom('general')">عام</button>
          <button class="room" :class="{ on: state.chatRoom === 'symbol' }" @click="setChatRoom('symbol')">{{ current?.name || 'السهم' }}</button>
        </template>
      </div>
      <div v-if="side === 'tape'" class="rows">
        <div v-for="(t, i) in state.trades" :key="t.at + '-' + i" class="trow">
          <span class="num" :class="t.side === 'buy' ? 'up' : 'down'">{{ money(t.price) }}</span>
          <span class="num">{{ qty(t.qty) }}</span>
          <span class="num muted">{{ time(t.at) }}</span>
        </div>
        <p v-if="!state.trades.length" class="empty">لا توجد صفقات بعد</p>
      </div>
      <template v-else>
        <div ref="chatBox" class="rows chat">
          <p v-for="m in state.chat" :key="m.id" class="msg"><b>{{ m.alias }}</b> {{ m.text }}</p>
          <p v-if="!state.chat.length" class="empty">لا توجد رسائل بعد</p>
        </div>
        <form class="say" @submit.prevent="say">
          <input v-model="chatText" maxlength="300" :placeholder="state.user ? 'اكتب رسالة…' : 'سجّل الدخول للمشاركة'" />
          <button class="primary small">إرسال</button>
        </form>
      </template>
    </section>

    <!-- under the chart: my open orders (signed in) and the top holders -->
    <section class="panel account">
      <div class="tabs">
        <button v-if="state.user" :class="{ on: tab === 'orders' }" @click="tab = 'orders'">أوامري المفتوحة ({{ state.orders.length }})</button>
        <button :class="{ on: tab === 'holders' }" @click="tab = 'holders'">كبار الملاك</button>
      </div>
      <table v-if="tab === 'holders'">
        <thead><tr><th>المالك في {{ current?.name }}</th><th>الكمية</th><th>النسبة من الأسهم المصدرة</th></tr></thead>
        <tbody>
          <tr v-for="h in state.holders.holders" :key="h.holder">
            <td><b>{{ h.holder }}</b> <small v-if="h.is_fund" class="tag">صندوق</small></td>
            <td class="num">{{ qty(h.qty) }}</td>
            <td class="num">{{ (h.share_bps / 100).toFixed(2) }}%</td>
          </tr>
          <tr v-if="!state.holders.holders.length"><td colspan="3" class="empty">لا يوجد ملاك بعد</td></tr>
        </tbody>
      </table>
      <table v-else-if="state.user">
        <thead><tr><th>السهم</th><th>الاتجاه</th><th>السعر</th><th>الكمية</th><th>المنفّذ</th><th>الصلاحية · المحجوز</th><th></th></tr></thead>
        <tbody>
          <tr v-for="o in state.orders" :key="o.id">
            <td class="num">{{ o.symbol }}</td>
            <td :class="o.side === 'buy' ? 'up' : 'down'">{{ o.side === 'buy' ? 'شراء' : 'بيع' }}</td>
            <template v-if="edit.id === o.id">
              <td><input v-model="edit.price" class="cellin" type="number" min="0.01" step="0.01" dir="ltr" title="السعر الجديد" /></td>
              <td><input v-model="edit.qty" class="cellin" type="number" min="1" step="1" dir="ltr" title="الكمية المتبقية الجديدة" /></td>
              <td class="num">{{ qty(o.filled_qty) }}</td>
              <td class="muted">{{ validUntil(o) }}</td>
              <td class="acts"><button class="primary small" @click="saveEdit()">حفظ</button><button class="ghost" @click="edit.id = null">تراجع</button></td>
            </template>
            <template v-else>
              <td class="num">{{ money(o.price) }}</td><td class="num">{{ qty(o.qty) }}</td><td class="num">{{ qty(o.filled_qty) }}</td>
              <td class="muted">{{ validUntil(o) }} <small class="num">· {{ o.side === 'buy' ? money(o.reserved_amount) : qty(o.qty - o.filled_qty) + ' سهم' }}</small></td>
              <td class="acts"><button v-if="o.price != null" class="ghost" @click="startEdit(o)">تعديل</button><button class="ghost" @click="cancel(o.id)">إلغاء</button></td>
            </template>
          </tr>
          <tr v-if="!state.orders.length"><td colspan="7" class="empty">لا توجد أوامر مفتوحة</td></tr>
        </tbody>
      </table>
    </section>
  </main>

  <main v-else class="page">
    <template v-if="page === 'portfolio' && state.user">
      <div class="cards">
        <div class="card"><span>صافي الثروة</span><b class="num">{{ money(state.netWorth) }}</b></div>
        <div class="card"><span>النقد المتاح</span><b class="num">{{ money(state.balances.cash) }}</b></div>
        <div class="card"><span>محجوز في أوامر</span><b class="num">{{ money(state.balances.reserved) }}</b></div>
      </div>
      <section class="panel">
        <h2>أسهمي <small>اضغط على السهم لفتحه في السوق</small></h2>
        <div class="scroll"><table>
        <thead><tr><th>السهم</th><th>الكمية</th><th>مرهونة</th><th>متوسط سعر الشراء</th><th>إجمالي تكلفة الشراء</th><th>آخر سعر</th><th>القيمة السوقية</th><th>الربح / الخسارة</th><th>النسبة</th></tr></thead>
        <tbody>
          <tr v-for="p in state.positions" :key="p.symbol" @click="show(p.symbol)">
            <td><b>{{ p.name }}</b><small class="num">{{ p.symbol }}</small></td><td class="num">{{ qty(p.qty) }}</td>
            <td class="num" :class="{ muted: !p.pledged_qty }">{{ p.pledged_qty ? qty(p.pledged_qty) : '—' }}</td>
            <td class="num">{{ money(p.avg_cost) }}</td>
            <td class="num">{{ money(p.market_value - p.unrealized_pnl) }}</td>
            <td class="num">{{ money(state.companies[p.symbol]?.last ?? p.last) }}</td>
            <td class="num">{{ money(p.market_value) }}</td>
            <td class="num" :class="p.unrealized_pnl > 0 ? 'up' : p.unrealized_pnl < 0 ? 'down' : ''">{{ money(p.unrealized_pnl) }}</td>
            <td class="num" :class="p.unrealized_pnl > 0 ? 'up' : p.unrealized_pnl < 0 ? 'down' : ''">
              {{ p.market_value - p.unrealized_pnl > 0 ? ((p.unrealized_pnl / (p.market_value - p.unrealized_pnl)) * 100).toFixed(2) + '%' : '—' }}</td>
          </tr>
          <tr v-if="!state.positions.length"><td colspan="9" class="empty">لا تملك أسهمًا بعد</td></tr>
        </tbody>
      </table></div>
      </section>
    </template>
    <template v-else-if="page === 'orders' && state.user">
      <section class="panel">
        <h2>أوامري المفتوحة <small>الأوامر التي لم تُنفذ كاملة بعد</small></h2>
        <div class="scroll"><table>
        <thead><tr><th>السهم</th><th>الاتجاه</th><th>السعر</th><th>الكمية</th><th>المنفّذ</th><th>الصلاحية · المحجوز</th><th></th></tr></thead>
        <tbody>
          <tr v-for="o in state.orders" :key="o.id">
            <td class="num">{{ o.symbol }}</td>
            <td :class="o.side === 'buy' ? 'up' : 'down'">{{ o.side === 'buy' ? 'شراء' : 'بيع' }}</td>
            <template v-if="edit.id === o.id">
              <td><input v-model="edit.price" class="cellin" type="number" min="0.01" step="0.01" dir="ltr" title="السعر الجديد" /></td>
              <td><input v-model="edit.qty" class="cellin" type="number" min="1" step="1" dir="ltr" title="الكمية المتبقية الجديدة" /></td>
              <td class="num">{{ qty(o.filled_qty) }}</td>
              <td class="muted">{{ validUntil(o) }}</td>
              <td class="acts"><button class="primary small" @click="saveEdit()">حفظ</button><button class="ghost" @click="edit.id = null">تراجع</button></td>
            </template>
            <template v-else>
              <td class="num">{{ money(o.price) }}</td><td class="num">{{ qty(o.qty) }}</td><td class="num">{{ qty(o.filled_qty) }}</td>
              <td class="muted">{{ validUntil(o) }} <small class="num">· {{ o.side === 'buy' ? money(o.reserved_amount) : qty(o.qty - o.filled_qty) + ' سهم' }}</small></td>
              <td class="acts"><button v-if="o.price != null" class="ghost" @click="startEdit(o)">تعديل</button><button class="ghost" @click="cancel(o.id)">إلغاء</button></td>
            </template>
          </tr>
          <tr v-if="!state.orders.length"><td colspan="7" class="empty">لا توجد أوامر مفتوحة</td></tr>
        </tbody>
      </table></div>
      </section>
    </template>
    <template v-else-if="page === 'mytrades' && state.user">
      <div class="cards">
        <div class="card"><span>عدد الصفقات</span><b class="num">{{ state.myTrades.length }}</b></div>
        <div class="card"><span>إجمالي الشراء</span><b class="num">{{ money(tradeTotals.buy) }}</b></div>
        <div class="card"><span>إجمالي البيع</span><b class="num">{{ money(tradeTotals.sell) }}</b></div>
        <div class="card"><span>العمولات المدفوعة</span><b class="num">{{ money(tradeTotals.commission) }}</b></div>
      </div>
      <section class="panel">
        <h2>صفقاتي <small>كل تنفيذ بسعره وعمولته، الأحدث أولًا</small></h2>
        <div class="scroll"><table>
          <thead><tr><th>الوقت</th><th>السهم</th><th>العملية</th><th>الكمية</th><th>سعر التنفيذ</th><th>القيمة</th><th>العمولة</th><th>الصافي</th><th>رقم الأمر</th></tr></thead>
          <tbody>
            <tr v-for="t in state.myTrades" :key="t.id" @click="show(t.symbol)">
              <td class="num muted">{{ stamp(t.executed_at) }}</td>
              <td><b>{{ t.name }}</b><small class="num">{{ t.symbol }}</small></td>
              <td :class="t.side === 'buy' ? 'up' : 'down'">{{ t.side === 'buy' ? 'شراء' : 'بيع' }}</td>
              <td class="num">{{ qty(t.qty) }}</td><td class="num">{{ money(t.price) }}</td>
              <td class="num">{{ money(t.value) }}</td><td class="num muted">{{ money(t.commission) }}</td>
              <td class="num">{{ t.side === 'buy' ? '-' : '+' }}{{ money(t.net) }}</td>
              <td class="num muted">{{ t.order_id }}</td>
            </tr>
            <tr v-if="!state.myTrades.length"><td colspan="9" class="empty">لا توجد عمليات منفذة بعد</td></tr>
          </tbody>
        </table></div>
      </section>
    </template>
    <BankPage v-else-if="page === 'bank' && state.user" />
    <AssembliesPage v-else-if="page === 'assemblies'" @open="show" />
    <section v-else-if="page === 'holders'" class="panel">
      <h2>ملاك الأسهم
        <select class="pick" :value="state.selected" @change="select($event.target.value)">
          <option v-for="c in rows" :key="c.symbol" :value="c.symbol">{{ c.name }} ({{ c.symbol }})</option>
        </select>
        <small>أكبر مئة مالك في الشركة المختارة</small></h2>
      <div class="scroll"><table>
        <thead><tr><th>الترتيب</th><th>المالك</th><th>عدد الأسهم</th><th>القيمة السوقية</th><th>النسبة من الأسهم المصدرة</th></tr></thead>
        <tbody>
          <tr v-for="(h, i) in state.holders.holders" :key="h.holder">
            <td class="num muted">{{ i + 1 }}</td>
            <td><b>{{ h.holder }}</b> <small v-if="h.is_fund" class="tag">صندوق</small></td>
            <td class="num">{{ qty(h.qty) }}</td>
            <td class="num">{{ big(h.qty * (current?.last ?? 0)) }}</td>
            <td class="num">{{ (h.share_bps / 100).toFixed(2) }}%</td>
          </tr>
          <tr v-if="!state.holders.holders.length"><td colspan="5" class="empty">لا يوجد ملاك بعد</td></tr>
        </tbody>
      </table></div>
    </section>
    <section v-else-if="page === 'alltrades'" class="panel">
      <h2>صفقات السوق <small>كل الصفقات المنفذة في السوق، تتحدث تلقائيًا</small></h2>
      <div class="scroll"><table>
        <thead><tr><th>الوقت</th><th>الشركة</th><th>السعر</th><th>الكمية</th><th>القيمة</th><th>النوع</th></tr></thead>
        <tbody>
          <tr v-for="t in state.marketTrades" :key="t.id" class="fresh" @click="show(t.symbol)">
            <td class="num muted">{{ stamp(t.executed_at) }}</td>
            <td><b>{{ t.name }}</b><small class="num">{{ t.symbol }}</small></td>
            <td class="num" :class="t.taker_side === 'buy' ? 'up' : 'down'">{{ money(t.price) }}</td>
            <td class="num">{{ qty(t.qty) }}</td>
            <td class="num">{{ money(t.price * t.qty) }}</td>
            <td :class="t.taker_side === 'buy' ? 'up' : 'down'">{{ t.taker_side === 'buy' ? 'شراء' : 'بيع' }}</td>
          </tr>
          <tr v-if="!state.marketTrades.length"><td colspan="6" class="empty">لا توجد صفقات بعد</td></tr>
        </tbody>
      </table></div>
    </section>
    <section v-else-if="page === 'ipos'" class="panel">
      <h2>الاكتتابات</h2>
      <div class="scroll"><table>
        <thead><tr><th>الشركة</th><th>سعر الطرح</th><th>المطروح</th><th>التغطية</th><th>الحالة</th><th>اكتتابي</th></tr></thead>
        <tbody>
          <tr v-for="i in state.ipos" :key="i.id">
            <td><b>{{ i.name }}</b><small class="num">{{ i.symbol }}</small></td>
            <td class="num">{{ money(i.price) }}</td><td class="num">{{ qty(i.shares_offered) }}</td>
            <td class="num">{{ (i.coverage_bps / 100).toFixed(0) }}%</td>
            <td>{{ i.status === 'listed' ? 'أُدرجت' : i.accepting ? 'مفتوح' : 'أُغلق، بانتظار التخصيص' }}</td>
            <td class="pair">
              <template v-if="i.my_requested != null">
                <span class="num">طلبت {{ qty(i.my_requested) }}</span>
                <span v-if="i.my_allocated != null" class="num up">خُصص {{ qty(i.my_allocated) }}</span>
              </template>
              <template v-else-if="i.accepting && state.user">

                <input v-model.number="ipoQty[i.id]" type="number" :min="i.min_qty" :max="i.max_qty" class="sm" dir="ltr" :placeholder="i.min_qty + ' – ' + i.max_qty" />
                <button class="primary small" @click="subscribe(i)">اكتتب</button>
              </template>
              <button v-else-if="i.accepting" class="small" @click="state.showAuth = true">سجّل الدخول للاكتتاب</button>
              <span v-else class="muted">—</span>
            </td>
          </tr>
          <tr v-if="!state.ipos.length"><td colspan="6" class="empty">لا توجد اكتتابات</td></tr>
        </tbody>
      </table></div>
    </section>
    <section v-else-if="page === 'whales'" class="panel">
      <h2>الهوامير <small>{{ state.whalesPeriod === 'worth' ? 'ترتيب المتداولين بصافي الثروة' : 'نسبة الربح والخسارة من التداول. الإيداعات وباقات السيولة والأسهم الممنوحة والقروض لا تُحسب' }}</small></h2>
      <div class="ranges pad">
        <button v-for="[id, label] in WHALE_TABS" :key="id" class="small" :class="{ on: state.whalesPeriod === id }" @click="whalesTab(id)">{{ label }}</button>
      </div>
      <div v-if="state.whalesPeriod !== 'worth'" class="gainers">
        <div v-for="[side, title, tone] in [['winners', 'أفضل 10 رابحين', 'up'], ['losers', 'أكثر 10 خاسرين', 'down']]" :key="side">
          <h3 :class="tone">{{ title }}</h3>
          <table>
            <thead><tr><th>#</th><th>المتداول</th><th>النسبة</th><th>أكبر أسهمه</th></tr></thead>
            <tbody>
              <tr v-for="w in state.gains[side]" :key="w.user_id" :class="{ sel: w.user_id === state.user?.id }">
                <td class="num">{{ w.rank }}</td><td><b>{{ w.alias }}</b></td>
                <td class="num" :class="tone">{{ pct(w.profit_bps) }}</td>
                <td class="tops"><span v-for="h in w.top" :key="h.symbol">{{ h.name }} <i class="num">{{ (h.bps / 100).toFixed(0) }}%</i></span>
                  <span v-if="!w.top.length" class="muted">لا يملك أسهمًا</span></td>
              </tr>
              <tr v-if="!state.gains[side].length"><td colspan="4" class="empty">{{ side === 'winners' ? 'لا يوجد رابحون في هذه الفترة بعد' : 'لا يوجد خاسرون في هذه الفترة' }}</td></tr>
            </tbody>
          </table>
        </div>
      </div>
      <div v-else class="scroll"><table>
        <thead><tr><th>#</th><th>المتداول</th><th>صافي الثروة</th><th>عدد الشركات</th><th>أكبر أسهمه</th></tr></thead>
        <tbody>
          <tr v-for="w in state.whales" :key="w.user_id" :class="{ sel: w.user_id === state.user?.id }">
            <td class="num">{{ w.rank }}</td><td><b>{{ w.alias }}</b></td>
            <td class="num">{{ money(w.net_worth) }}</td><td class="num muted">{{ w.holdings }}</td>
            <td class="tops"><span v-for="h in w.top" :key="h.symbol">{{ h.name }} <i class="num">{{ (h.bps / 100).toFixed(0) }}%</i></span></td>
          </tr>
          <tr v-if="!state.whales.length"><td colspan="5" class="empty">لا يوجد متداولون بعد</td></tr>
        </tbody>
      </table></div>
    </section>
  </main>
  </div>
  </div>

  <div class="toasts"><div v-for="t in state.toasts" :key="t.id" class="toast" :class="t.kind">{{ t.text }}<b v-if="t.count > 1" class="num" dir="ltr">×{{ t.count }}</b></div></div>
  <AuthModal v-if="state.showAuth" />
</template>
