<script setup>
// The trading chart: candles in several timeframes, technical indicators,
// and drawing tools (trend lines, levels, Fibonacci and more). What a trader
// draws is kept in the browser, per share.
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { dispose, init } from 'klinecharts'
import { api, isoTime, onTrade, state, themeColors } from './store'

const emit = defineEmits(['pick'])
const el = ref(null)
let chart = null, live = null, lastBar = null, stop = null

const PERIODS = [
  { id: '1m', label: 'دقيقة', type: 'minute', span: 1, ms: 60000 },
  { id: '5m', label: '5 د', type: 'minute', span: 5, ms: 300000 },
  { id: '15m', label: '15 د', type: 'minute', span: 15, ms: 900000 },
  { id: '1h', label: 'ساعة', type: 'hour', span: 1, ms: 3600000 },
  { id: '1d', label: 'يومي', type: 'day', span: 1 },
  { id: '1w', label: 'أسبوعي', type: 'week', span: 1 },
  { id: '1M', label: 'شهري', type: 'month', span: 1 },
]
const TOOLS = [
  { id: 'segment', label: 'خط اتجاه' },
  { id: 'rayLine', label: 'خط ممتد' },
  { id: 'horizontalStraightLine', label: 'خط أفقي' },
  { id: 'verticalStraightLine', label: 'خط عمودي' },
  { id: 'priceLine', label: 'خط سعر' },
  { id: 'parallelStraightLine', label: 'قناة متوازية' },
  { id: 'priceChannelLine', label: 'قناة سعرية' },
  { id: 'fibonacciLine', label: 'فيبوناتشي' },
  { id: 'simpleAnnotation', label: 'ملاحظة' },
]
const ON_PRICE = [['MA', 'المتوسط المتحرك MA'], ['EMA', 'المتوسط الأسي EMA'], ['BOLL', 'بولنجر BOLL'], ['SAR', 'بارابوليك SAR']]
const BELOW = [['VOL', 'الحجم'], ['MACD', 'MACD'], ['RSI', 'RSI'], ['KDJ', 'ستوكاستيك KDJ'], ['DMI', 'قوة الاتجاه DMI'], ['OBV', 'OBV'], ['CCI', 'CCI'], ['WR', 'Williams %R']]

const stored = (key, fallback) => { try { return JSON.parse(localStorage.getItem(key)) ?? fallback } catch { return fallback } }
const store = (key, value) => { try { localStorage.setItem(key, JSON.stringify(value)) } catch { /* private mode: keep it for this visit only */ } }

const ui = reactive({
  period: stored('chart:period', '1d'),
  indicators: stored('chart:indicators', ['VOL']),
  tool: '',          // the drawing tool waiting for clicks on the chart
  menu: '',          // 'tools' | 'indicators'
  drawings: 0,
})
const period = () => PERIODS.find((p) => p.id === ui.period) ?? PERIODS[4]
// Each indicator drawn under the price needs room of its own.
const height = computed(() => 340 + 95 * ui.indicators.filter((n) => BELOW.some(([b]) => b === n)).length)

// --- data ------------------------------------------------------------------

const toBar = (c) => ({
  timestamp: Date.parse(isoTime(c.bucket)), open: c.open / 100, high: c.high / 100, low: c.low / 100, close: c.close / 100, volume: Number(c.volume),
})
const PAGE = 1000

async function getBars({ type, timestamp, symbol, callback }) {
  // The library calls older bars "forward" (they go in front of the list).
  if (type === 'backward' || type === 'update') return callback([])
  try {
    const before = type === 'forward' && timestamp ? `&before=${timestamp}` : ''
    const data = await api('GET', `/market/${symbol.ticker}/candles?interval=${ui.period}&limit=${PAGE}${before}`)
    const bars = data.candles.map(toBar)
    if (type === 'init') lastBar = bars.at(-1) ?? null
    callback(bars, { forward: bars.length === PAGE, backward: false })
  } catch { callback([]) }
}

// Where the bar holding this moment starts, in Riyadh time.
function barStart(ms) {
  const p = period()
  if (p.ms) return Math.floor(ms / p.ms) * p.ms
  const RIYADH = 3 * 3600000
  const d = new Date(ms + RIYADH)
  if (p.type === 'month') return Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), 1) - RIYADH
  let day = Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate())
  if (p.type === 'week') day -= d.getUTCDay() * 86400000          // the week starts on Sunday
  return day - RIYADH
}

function applyTrade(t) {
  if (!live) return
  const start = barStart(t.at), price = t.price / 100
  if (!lastBar || start > lastBar.timestamp) {
    lastBar = { timestamp: start, open: price, high: price, low: price, close: price, volume: t.qty }
  } else {
    lastBar = { ...lastBar, high: Math.max(lastBar.high, price), low: Math.min(lastBar.low, price), close: price, volume: (lastBar.volume ?? 0) + t.qty }
  }
  live(lastBar)
}

// --- drawings ----------------------------------------------------------------

const drawKey = () => 'chart:draw:' + state.selected
const events = {
  onDrawEnd: () => { ui.tool = ''; saveDrawings(); return false },
  onPressedMoveEnd: () => { saveDrawings(); return false },
  onRightClick: (e) => { chart.removeOverlay({ id: e.overlay.id }); saveDrawings(); return true },
}
function saveDrawings() {
  const list = chart.getOverlays().filter((o) => o.points.length && TOOLS.some((t) => t.id === o.name))
    .map((o) => ({ name: o.name, points: o.points.map((p) => ({ timestamp: p.timestamp, value: p.value })), text: o.extendData ?? undefined }))
  ui.drawings = list.length
  store(drawKey(), list)
}
function restoreDrawings() {
  chart.removeOverlay()
  const list = stored(drawKey(), [])
  for (const d of list) chart.createOverlay({ name: d.name, points: d.points, extendData: d.text, ...events })
  ui.drawings = list.length
}
function draw(tool) {
  ui.menu = ''
  if (ui.tool) chart.removeOverlay({ id: ui.tool.id })          // an unfinished drawing is dropped
  const extendData = tool.id === 'simpleAnnotation' ? (prompt('نص الملاحظة') || '').trim() : undefined
  if (tool.id === 'simpleAnnotation' && !extendData) { ui.tool = ''; return }
  const id = chart.createOverlay({ name: tool.id, extendData, ...events })
  ui.tool = id ? { id, label: tool.label } : ''
}
function cancelDraw() {
  if (ui.tool) chart.removeOverlay({ id: ui.tool.id })
  ui.tool = ''
}
function clearDrawings() {
  ui.menu = ''
  if (!ui.drawings || !confirm('مسح كل ما رسمته على هذا السهم؟')) return
  chart.removeOverlay()
  ui.tool = ''
  saveDrawings()
}

// --- indicators ----------------------------------------------------------------

function showIndicator(name) {
  if (ON_PRICE.some(([n]) => n === name)) chart.createIndicator({ name, paneId: 'candle_pane' }, true)
  else chart.createIndicator({ name })
}
function toggleIndicator(name) {
  const on = ui.indicators.includes(name)
  if (on) chart.removeIndicator({ name })
  else showIndicator(name)
  ui.indicators = on ? ui.indicators.filter((n) => n !== name) : [...ui.indicators, name]
  store('chart:indicators', ui.indicators)
  nextTick(() => chart.resize())
}

function setPeriod(p) {
  ui.period = p.id
  store('chart:period', p.id)
  lastBar = null
  chart.setPeriod({ type: p.type, span: p.span })
}

// A plain click on the chart sends that price to the order ticket.
function pickPrice(e) {
  if (ui.tool || !chart) return
  const box = el.value.getBoundingClientRect()
  const point = chart.convertFromPixel([{ x: e.clientX - box.left, y: e.clientY - box.top }], { paneId: 'candle_pane' })[0]
  if (point?.value > 0) emit('pick', Math.round(point.value * 100))
}

// Colours follow the site's look (dark or light) and are re-applied when it changes.
function chartStyles() {
  const c = themeColors()
  const bar = { upColor: c.up, downColor: c.down, noChangeColor: c.text, upBorderColor: c.up, downBorderColor: c.down,
    noChangeBorderColor: c.text, upWickColor: c.up, downWickColor: c.down, noChangeWickColor: c.text }
  return {
    grid: { horizontal: { color: c.grid }, vertical: { color: c.grid } },
    candle: { bar, tooltip: { title: { show: false } } },
    indicator: { bars: [{ upColor: c.up + '88', downColor: c.down + '88', noChangeColor: c.text }] },
    xAxis: { axisLine: { color: c.axis }, tickLine: { color: c.axis }, tickText: { color: c.text } },
    yAxis: { axisLine: { color: c.axis }, tickLine: { color: c.axis }, tickText: { color: c.text } },
    separator: { color: c.axis },
    crosshair: { horizontal: { text: { backgroundColor: c.tag } }, vertical: { text: { backgroundColor: c.tag } } },
  }
}
watch(() => state.theme, () => nextTick(() => chart?.setStyles(chartStyles())))

onMounted(() => {
  chart = init(el.value, { locale: 'en-US', timezone: 'Asia/Riyadh', styles: chartStyles() })
  chart.setDataLoader({
    getBars,
    subscribeBar: ({ callback }) => { live = callback },
    unsubscribeBar: () => { live = null },
  })
  const p = period()
  chart.setPeriod({ type: p.type, span: p.span })
  for (const name of ui.indicators) showIndicator(name)
  if (state.selected) { chart.setSymbol({ ticker: state.selected, pricePrecision: 2, volumePrecision: 0 }); restoreDrawings() }
  stop = onTrade(applyTrade)
})

watch(() => state.selected, (symbol) => {
  if (!chart || !symbol) return
  ui.tool = ''
  lastBar = null
  chart.setSymbol({ ticker: symbol, pricePrecision: 2, volumePrecision: 0 })
  restoreDrawings()
})
onBeforeUnmount(() => { stop?.(); if (el.value) dispose(el.value) })
</script>

<template>
  <div class="chartbox">
    <div class="chartbar">
      <button v-for="p in PERIODS" :key="p.id" class="small" :class="{ on: ui.period === p.id }" @click="setPeriod(p)">{{ p.label }}</button>
      <span class="gap"></span>
      <div class="drop">
        <button class="small" :class="{ on: ui.menu === 'tools' }" @click="ui.menu = ui.menu === 'tools' ? '' : 'tools'">أدوات الرسم</button>
        <div v-if="ui.menu === 'tools'" class="dropmenu">
          <button v-for="t in TOOLS" :key="t.id" @click="draw(t)">{{ t.label }}</button>
          <button class="danger" :disabled="!ui.drawings" @click="clearDrawings">مسح كل الرسومات ({{ ui.drawings }})</button>
        </div>
      </div>
      <div class="drop">
        <button class="small" :class="{ on: ui.menu === 'indicators' }" @click="ui.menu = ui.menu === 'indicators' ? '' : 'indicators'">المؤشرات الفنية</button>
        <div v-if="ui.menu === 'indicators'" class="dropmenu">
          <small>على السعر</small>
          <label v-for="[name, label] in ON_PRICE" :key="name"><input type="checkbox" :checked="ui.indicators.includes(name)" @change="toggleIndicator(name)" /> {{ label }}</label>
          <small>تحت الرسم</small>
          <label v-for="[name, label] in BELOW" :key="name"><input type="checkbox" :checked="ui.indicators.includes(name)" @change="toggleIndicator(name)" /> {{ label }}</label>
        </div>
      </div>
      <span v-if="ui.tool" class="drawing">ارسم «{{ ui.tool.label }}» بالنقر على الرسم <button class="small" @click="cancelDraw">إلغاء</button></span>
      <span v-else-if="ui.drawings" class="muted hint">الزر الأيمن على أي رسمة يحذفها</span>
    </div>
    <div ref="el" class="chart" :style="{ minHeight: height + 'px' }" @click="pickPrice" @contextmenu.prevent></div>
  </div>
</template>
