<script setup>
// Admin panel: members, market settings, the market maker, scenarios, halts and news.
// The engine applies changes within five seconds and the bot on its next cycle.
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import AdminCompanies from './AdminCompanies.vue'
import AdminForum from './AdminForum.vue'
import AdminMaker from './AdminMaker.vue'
import AdminPackages from './AdminPackages.vue'
import AdminAssemblies from './AdminAssemblies.vue'
import { api, isoTime, money, state, toast } from './store'

const data = ref(null)
const settings = reactive({})
const edits = reactive({}) // per symbol: fields being edited
// kind: 'up' (positive, the price rises), 'down' (negative, it falls) or 'none'; impact is the size in percent.
const news = reactive({ symbol: '', title: '', body: '', kind: 'up', impact: 3, minutes: 15 })
const newsImpact = () => (news.kind === 'none' ? 0 : Math.round(Math.abs(Number(news.impact)) * 100) * (news.kind === 'up' ? 1 : -1))
const ipo = reactive({ symbol: '', name: '', sector: '', price: '', tick: 0.01, offered: 100000, maker: 500000, min: 10, max: 5000, minutes: 60 })
const ipos = ref([])
const loadIpos = async () => { try { ipos.value = (await api('GET', '/ipos')).ipos } catch { /* shown on next refresh */ } }
async function createIpo() {
  try {
    await api('POST', '/admin/ipos', { symbol: ipo.symbol, name: ipo.name, sector: ipo.sector || null,
      price: Math.round(Number(ipo.price) * 100), tick_size: Math.round(Number(ipo.tick) * 100),
      shares_offered: ipo.offered, maker_shares: ipo.maker, min_qty: ipo.min, max_qty: ipo.max, minutes: ipo.minutes })
    toast('أُعلن الاكتتاب', 'good'); ipo.symbol = ''; ipo.name = ''
    loadIpos()
  } catch (e) { toast(e.message, 'bad') }
}
async function allocateIpo(i) {
  try {
    const r = await api('POST', `/admin/ipos/${i.id}/allocate`)
    toast(`خُصص ${r.sold} سهم لـ ${r.subscribers} مكتتب، وأُدرجت الشركة`, 'good')
    loadIpos(); refresh()
  } catch (e) { toast(e.message, 'bad') }
}
// ---- sections of the panel
const atab = ref('market')
const ATABS = [
  { id: 'market', label: 'السوق وصانع السوق' }, { id: 'maker', label: 'غرفة الصانع' }, { id: 'members', label: 'الأعضاء' },
  { id: 'companies', label: 'الشركات والأسهم' }, { id: 'transfer', label: 'نقل ملكية الأسهم' },
  { id: 'ipos', label: 'الاكتتابات' }, { id: 'news', label: 'الأخبار والإعلانات' }, { id: 'forum', label: 'المنتدى' },
  { id: 'packages', label: 'باقات السيولة' }, { id: 'assemblies', label: 'الجمعيات والتوزيعات' },
]

// ---- members
const members = reactive({ total: 0, users: [], q: '' })
const editing = reactive({ id: null, kind: '', value: '' }) // the row with an open balance or password form
const ROLES = { trader: 'متداول', moderator: 'مشرف', admin: 'مدير' }
const STATUS = { active: 'نشط', suspended: 'موقوف', banned: 'محظور' }
const joined = (s) => new Date(Date.parse(isoTime(s))).toLocaleDateString('en-GB', { timeZone: state.market.timezone })
async function loadMembers() {
  try {
    const d = await api('GET', '/admin/users' + (members.q ? '?q=' + encodeURIComponent(members.q) : ''))
    members.total = d.total; members.users = d.users
  } catch (e) { toast(e.message, 'bad') }
}
let searchTimer = null
const searchMembers = () => { clearTimeout(searchTimer); searchTimer = setTimeout(loadMembers, 300) }
async function memberCall(method, u, what, body, done) {
  try {
    await api(method, `/admin/users/${u.id}/${what}`, body)
    toast(done, 'good'); editing.id = null
    await loadMembers()
  } catch (e) { toast(e.message, 'bad') }
}
const setStatus = (u, status) => memberCall('PUT', u, 'status', { status },
  status === 'active' ? 'فُعّل حساب ' + u.alias : status === 'banned' ? 'حُظر ' + u.alias : 'أُوقف حساب ' + u.alias)
const setRole = (u, role) => memberCall('PUT', u, 'role', { role }, `صار ${u.alias} ${ROLES[role]}`)
const openForm = (u, kind) => { Object.assign(editing, editing.id === u.id && editing.kind === kind ? { id: null } : { id: u.id, kind, value: '' }) }
function moveBalance(u, sign) {
  const amount = Math.round(Number(editing.value) * 100) * sign
  if (!amount) return toast('اكتب المبلغ بالريال', 'bad')
  memberCall('POST', u, 'balance', { amount }, sign > 0 ? 'أُودع المبلغ في حساب ' + u.alias : 'خُصم المبلغ من حساب ' + u.alias)
}
const setPassword = (u) => memberCall('PUT', u, 'password', { password: editing.value }, 'تغيّرت كلمة مرور ' + u.alias)

// ---- a member's shares: give from, or return to, the liquidity fund
const holdings = reactive({ rows: [], symbol: '', qty: '' })
const count = (n) => Number(n).toLocaleString('en-US')
async function loadHoldings(u) {
  try { holdings.rows = (await api('GET', `/admin/users/${u.id}/positions`)).positions } catch (e) { toast(e.message, 'bad') }
}
function openShares(u) {
  openForm(u, 'shares')
  holdings.rows = []; holdings.qty = ''
  holdings.symbol ||= data.value.companies[0]?.symbol ?? ''
  if (editing.id === u.id) loadHoldings(u)
}
async function moveShares(u, symbol, n) {
  if (!n) return toast('اكتب عدد الأسهم', 'bad')
  try {
    await api('POST', `/admin/users/${u.id}/shares`, { symbol, qty: n })
    toast(n > 0 ? `أُضيف ${count(n)} سهم إلى ${u.alias}` : `سُحب ${count(-n)} سهم من ${u.alias}`, 'good')
    holdings.qty = ''
    await Promise.all([loadHoldings(u), loadMembers()])
  } catch (e) { toast(e.message, 'bad') }
}

// ---- transfer of ownership between two members
const transfer = reactive({ symbol: '', from: null, to: null, qty: '', free: null })
async function transferFree() {
  transfer.free = null
  if (!transfer.from || !transfer.symbol) return
  try {
    const rows = (await api('GET', `/admin/users/${transfer.from}/positions`)).positions
    transfer.free = rows.find((r) => r.symbol === transfer.symbol)?.free ?? 0
  } catch (e) { toast(e.message, 'bad') }
}
async function doTransfer() {
  try {
    await api('POST', '/admin/shares/transfer', { symbol: transfer.symbol, from_user_id: transfer.from, to_user_id: transfer.to, qty: Math.floor(Number(transfer.qty)) })
    toast('نُقلت ملكية ' + count(Math.floor(Number(transfer.qty))) + ' سهم', 'good')
    transfer.qty = ''
    await Promise.all([transferFree(), loadMembers()])
  } catch (e) { toast(e.message, 'bad') }
}

let timer = null

function apply(d) {
  data.value = d
  if (!Object.keys(settings).length) {
    Object.assign(settings, d.settings, { starting_sar: d.settings.starting_balance_halalas / 100 })
    settings.market_days = [...d.settings.market_days]
  }
  for (const c of d.companies) {
    edits[c.symbol] ??= { spread_bps: c.spread_bps, levels: c.levels, qty_min: c.qty_min, qty_max: c.qty_max,
      noise_pct: c.noise_pct, target: '', minutes: 15 }
  }
  if (!news.symbol && d.companies.length) news.symbol = d.companies[0].symbol
}

async function call(method, path, body, done) {
  try {
    apply(await api(method, '/admin' + path, body))
    if (done) toast(done, 'good')
  } catch (e) {
    toast(e.message, 'bad')
  }
}

const refresh = () => call('GET', '/overview')
const saveSettings = () => call('PUT', '/settings', {
  starting_balance_halalas: Math.round(Number(settings.starting_sar) * 100),
  market_open: settings.market_open, market_close: settings.market_close,
  market_hours_enforced: settings.market_hours_enforced,
  market_days: settings.market_days, commission_bps: Number(settings.commission_bps),
  financing_enabled: settings.financing_enabled, financing_fee_bps: settings.financing_fee_bps,
  financing_days: settings.financing_days, financing_max_ratio_bps: settings.financing_max_ratio_bps,
  margin_call_bps: settings.margin_call_bps, liquidation_bps: settings.liquidation_bps,
  pledge_enabled: settings.pledge_enabled, pledge_ltv_bps: settings.pledge_ltv_bps, pledge_fee_bps: settings.pledge_fee_bps,
  pledge_days: settings.pledge_days, pledge_call_bps: settings.pledge_call_bps, pledge_foreclose_bps: settings.pledge_foreclose_bps,
}, 'حُفظت الإعدادات')
const DAYS = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت']
async function rollDay() {
  if (!confirm('إغلاق اليوم الآن؟ أسعار اليوم تصير إغلاق يوم سابق، كل بيانات السوق ترجع يومًا، أوامر اليوم المفتوحة تنتهي، وتبدأ جلسة جديدة. لا يمكن التراجع.')) return
  try {
    const r = await api('POST', '/admin/roll-day')
    toast(r.message, 'good')
    refresh()
  } catch (e) { toast(e.message, 'bad') }
}
const toggleBots = () => call('PUT', '/settings', { bots_enabled: !data.value.settings.bots_enabled },
  data.value.settings.bots_enabled ? 'أُوقفت كل البوتات' : 'شُغّلت البوتات')
const saveBot = (c) => {
  const e = edits[c.symbol]
  call('PUT', '/bots/' + c.symbol, { spread_bps: e.spread_bps, levels: e.levels, qty_min: e.qty_min, qty_max: e.qty_max, noise_pct: e.noise_pct }, 'حُفظ ' + c.name)
}
const toggleBot = (c) => call('PUT', '/bots/' + c.symbol, { enabled: !c.enabled })
const startScenario = (c) => {
  const e = edits[c.symbol]
  call('PUT', '/bots/' + c.symbol, { target_price: Math.round(Number(e.target) * 100), target_minutes: e.minutes }, 'بدأ السيناريو على ' + c.name)
}
const stopScenario = (c) => call('PUT', '/bots/' + c.symbol, { target_price: null })
const toggleHalt = (c) => call('PUT', `/companies/${c.symbol}/status`, { status: c.status === 'halted' ? 'trading' : 'halted' })
const publish = async () => {
  await call('POST', '/news', { symbol: news.symbol, title: news.title, body: news.body, impact_bps: newsImpact(), minutes: news.minutes },
    news.kind === 'up' ? 'نُشر الخبر الإيجابي' : news.kind === 'down' ? 'نُشر الخبر السلبي' : 'نُشر الخبر')
  news.title = ''; news.body = ''
}

onMounted(() => { refresh(); loadIpos(); loadMembers(); timer = setInterval(() => { refresh(); loadIpos() }, 5000) })
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div v-if="data" class="admin">
    <nav class="bank-tabs">
      <button v-for="t in ATABS" :key="t.id" :class="{ on: atab === t.id }" @click="atab = t.id">{{ t.label }}</button>
    </nav>
    <section v-show="atab === 'market'" class="panel pad">
      <h3>السوق <button class="danger small" :disabled="data.settings.day_roll_pending" @click="rollDay">
        {{ data.settings.day_roll_pending ? 'جارٍ إغلاق اليوم…' : 'أغلق اليوم وابدأ جلسة جديدة' }}</button>
        <span v-if="data.settings.day_roll_done" class="muted">آخر إغلاق يدوي: {{ new Date(data.settings.day_roll_done.at).toLocaleString('en-GB') }}</span></h3>
      <div class="row">
        <label>الافتتاح<input v-model="settings.market_open" type="time" dir="ltr" /></label>
        <label>الإغلاق<input v-model="settings.market_close" type="time" dir="ltr" /></label>
        <label class="check"><input v-model="settings.market_hours_enforced" type="checkbox" /> تطبيق أوقات السوق</label>
        <label>الرصيد الابتدائي (ريال)<input v-model="settings.starting_sar" type="number" min="0" dir="ltr" /></label>
        <label>العمولة (نقطة أساس)<input v-model="settings.commission_bps" type="number" min="0" max="100" step="0.1" dir="ltr" /></label>
      </div>
      <div class="row">
        <span class="muted">أيام التداول</span>
        <label v-for="(d, i) in DAYS" :key="i" class="check"><input v-model="settings.market_days" type="checkbox" :value="i" /> {{ d }}</label>
      </div>
      <div class="row">
        <label class="check"><input v-model="settings.financing_enabled" type="checkbox" /> التمويل مفعّل</label>
        <label>رسم التمويل (نقطة أساس)<input v-model.number="settings.financing_fee_bps" type="number" min="0" dir="ltr" /></label>
        <label>مدة التمويل (يوم)<input v-model.number="settings.financing_days" type="number" min="1" dir="ltr" /></label>
        <label>حد التمويل من الحقوق (نقطة أساس)<input v-model.number="settings.financing_max_ratio_bps" type="number" min="0" dir="ltr" /></label>
        <label>تنبيه الهامش (نقطة أساس)<input v-model.number="settings.margin_call_bps" type="number" min="1" dir="ltr" /></label>
        <label>التسييل (نقطة أساس)<input v-model.number="settings.liquidation_bps" type="number" min="1" dir="ltr" /></label>
        <label class="check"><input v-model="settings.pledge_enabled" type="checkbox" /> قروض الرهن مفعّلة</label>
        <label>حد قرض الرهن من قيمة الأسهم (نقطة أساس)<input v-model.number="settings.pledge_ltv_bps" type="number" min="100" dir="ltr" /></label>
        <label>رسم قرض الرهن (نقطة أساس)<input v-model.number="settings.pledge_fee_bps" type="number" min="0" dir="ltr" /></label>
        <label>مدة قرض الرهن (يوم)<input v-model.number="settings.pledge_days" type="number" min="1" dir="ltr" /></label>
        <label>تنبيه تغطية الرهن (نقطة أساس)<input v-model.number="settings.pledge_call_bps" type="number" min="100" dir="ltr" /></label>
        <label>تنفيذ الرهن (نقطة أساس)<input v-model.number="settings.pledge_foreclose_bps" type="number" min="100" dir="ltr" /></label>
        <button class="primary" @click="saveSettings">حفظ</button>
      </div>
      <div class="stats">
        <span>المتداولون <b class="num">{{ data.stats.users }}</b></span>
        <span>أوامر مفتوحة <b class="num">{{ data.stats.open_orders }}</b></span>
        <span>صفقات اليوم <b class="num">{{ data.stats.trades_today }}</b></span>
        <span :class="data.stats.ledger_sum === 0 ? 'up' : 'down'">
          مطابقة الدفتر <b>{{ data.stats.ledger_sum === 0 ? 'سليمة' : 'فرق ' + money(data.stats.ledger_sum) }}</b></span>
        <span :class="data.stats.registry_mismatches === 0 ? 'up' : 'down'">
          سجل الملكية <b>{{ data.stats.registry_mismatches === 0 ? 'مطابق للأسهم الحرة' : data.stats.registry_mismatches + ' شركة غير مطابقة' }}</b></span>
      </div>
    </section>

    <section v-show="atab === 'market'" class="panel pad">
      <h3>صانع السوق
        <button :class="data.settings.bots_enabled ? 'danger' : 'primary'" @click="toggleBots">
          {{ data.settings.bots_enabled ? 'إيقاف كل البوتات' : 'تشغيل البوتات' }}</button>
      </h3>
      <div class="scroll">
        <table>
          <thead><tr>
            <th>السهم</th><th>آخر سعر</th><th>البوت</th><th>الفارق (نقطة أساس)</th><th>المستويات</th>
            <th>الكمية من – إلى</th><th>الضجيج %</th><th></th><th>سيناريو: السعر المستهدف / الدقائق</th><th>التداول</th>
          </tr></thead>
          <tbody>
            <tr v-for="c in data.companies" :key="c.symbol">
              <td><b>{{ c.name }}</b><small class="num">{{ c.symbol }}</small></td>
              <td class="num">{{ money(c.last) }}</td>
              <td><button :class="c.enabled ? 'on' : ''" @click="toggleBot(c)">{{ c.enabled ? 'يعمل' : 'متوقف' }}</button></td>
              <td><input v-model.number="edits[c.symbol].spread_bps" type="number" min="1" max="500" class="xs" dir="ltr" /></td>
              <td><input v-model.number="edits[c.symbol].levels" type="number" min="1" max="10" class="xs" dir="ltr" /></td>
              <td class="pair"><input v-model.number="edits[c.symbol].qty_min" type="number" min="1" class="sm" dir="ltr" />
                <input v-model.number="edits[c.symbol].qty_max" type="number" min="1" class="sm" dir="ltr" /></td>
              <td><input v-model.number="edits[c.symbol].noise_pct" type="number" min="0" max="100" class="xs" dir="ltr" /></td>
              <td><button @click="saveBot(c)">حفظ</button></td>
              <td class="pair">
                <template v-if="c.target_price">
                  <span class="num up">← {{ money(c.target_price) }}</span>
                  <button @click="stopScenario(c)">إيقاف</button>
                </template>
                <template v-else>
                  <input v-model="edits[c.symbol].target" type="number" :step="c.tick_size / 100" class="sm" dir="ltr"
                    :placeholder="money(c.low_limit) + ' – ' + money(c.high_limit)" />
                  <input v-model.number="edits[c.symbol].minutes" type="number" min="1" max="1440" class="xs" dir="ltr" />
                  <button :disabled="!edits[c.symbol].target" @click="startScenario(c)">ابدأ</button>
                </template>
              </td>
              <td><button :class="c.status === 'halted' ? 'danger' : ''" @click="toggleHalt(c)">
                {{ c.status === 'halted' ? 'موقوف — استئناف' : 'إيقاف' }}</button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-show="atab === 'members'" class="panel pad">
      <h3>الأعضاء <span class="muted">{{ members.total }} عضو</span>
        <input v-model="members.q" class="search" placeholder="بحث بالاسم أو الاسم المستعار أو الجوال" @input="searchMembers" /></h3>
      <div class="scroll">
        <table>
          <thead><tr><th>العضو</th><th>الجوال</th><th>الدور</th><th>الحالة</th><th>النقد المتاح</th><th>محجوز</th><th>أسهم</th><th>أوامر مفتوحة</th><th>التسجيل</th><th>إجراءات</th></tr></thead>
          <tbody>
            <template v-for="u in members.users" :key="u.id">
              <tr>
                <td><b>{{ u.alias }}</b><small>{{ u.name }}</small></td>
                <td class="num">{{ u.mobile }}</td>
                <td>
                  <span v-if="u.id === state.user?.id">{{ ROLES[u.role] }} (أنت)</span>
                  <select v-else :value="u.role" @change="setRole(u, $event.target.value)">
                    <option v-for="(label, r) in ROLES" :key="r" :value="r">{{ label }}</option>
                  </select>
                </td>
                <td :class="u.status === 'active' ? 'up' : 'down'">{{ STATUS[u.status] }}</td>
                <td class="num">{{ money(u.cash) }}</td><td class="num muted">{{ money(u.reserved) }}</td>
                <td class="num">{{ u.holdings }}</td><td class="num">{{ u.open_orders }}</td>
                <td class="num muted">{{ joined(u.created_at) }}</td>
                <td class="acts">
                  <button class="small" @click="openForm(u, 'balance')">الرصيد</button>
                  <button class="small" @click="openShares(u)">الأسهم</button>
                  <template v-if="u.id !== state.user?.id">
                    <button class="small" @click="openForm(u, 'password')">كلمة المرور</button>
                    <button v-if="u.status === 'active'" class="small" @click="setStatus(u, 'suspended')">إيقاف</button>
                    <button v-else class="small" @click="setStatus(u, 'active')">تفعيل</button>
                    <button v-if="u.status !== 'banned'" class="small danger" @click="setStatus(u, 'banned')">حظر</button>
                  </template>
                </td>
              </tr>
              <tr v-if="editing.id === u.id" class="editrow">
                <td colspan="10">
                  <form v-if="editing.kind === 'balance'" class="row" @submit.prevent="moveBalance(u, 1)">
                    <label>المبلغ (ريال)<input v-model="editing.value" type="number" min="0.01" step="0.01" required dir="ltr" /></label>
                    <button class="primary small">إيداع في حسابه</button>
                    <button type="button" class="small danger" @click="moveBalance(u, -1)">خصم من حسابه</button>
                    <span class="muted">الخصم من النقد المتاح فقط، والمحجوز في الأوامر لا يُمس.</span>
                  </form>
                  <div v-else-if="editing.kind === 'shares'" class="shares">
                    <table>
                      <thead><tr><th>السهم</th><th>يملك</th><th>حرة</th><th>في أوامر بيع</th><th>مرهونة</th><th>متوسط التكلفة</th><th>القيمة</th><th></th></tr></thead>
                      <tbody>
                        <tr v-for="h in holdings.rows" :key="h.symbol">
                          <td><b>{{ h.name }}</b><small class="num">{{ h.symbol }}</small></td>
                          <td class="num">{{ count(h.qty) }}</td><td class="num">{{ count(h.free) }}</td>
                          <td class="num muted">{{ count(h.in_orders) }}</td><td class="num muted">{{ count(h.pledged) }}</td>
                          <td class="num">{{ money(h.avg_cost) }}</td><td class="num">{{ money(h.value) }}</td>
                          <td><button class="small danger" :disabled="!h.free" @click="moveShares(u, h.symbol, -h.free)">اسحب الحرة كلها</button></td>
                        </tr>
                        <tr v-if="!holdings.rows.length"><td colspan="8" class="empty">لا يملك أسهمًا</td></tr>
                      </tbody>
                    </table>
                    <form class="row" @submit.prevent="moveShares(u, holdings.symbol, Math.floor(Number(holdings.qty)))">
                      <label>الشركة<select v-model="holdings.symbol" required>
                        <option v-for="c in data.companies" :key="c.symbol" :value="c.symbol">{{ c.name }} ({{ c.symbol }})</option></select></label>
                      <label>عدد الأسهم<input v-model="holdings.qty" type="number" min="1" step="1" required dir="ltr" /></label>
                      <button class="primary small">أضف إلى محفظته</button>
                      <button type="button" class="small danger" @click="moveShares(u, holdings.symbol, -Math.floor(Number(holdings.qty)))">اسحب من محفظته</button>
                      <span class="muted">الأسهم تأتي من صندوق السيولة وتعود إليه، بآخر سعر وبدون نقد.</span>
                    </form>
                  </div>
                  <form v-else class="row" @submit.prevent="setPassword(u)">
                    <label>كلمة مرور جديدة (8 أحرف على الأقل)<input v-model="editing.value" type="text" minlength="8" required dir="ltr" /></label>
                    <button class="primary small">تغيير</button>
                    <span class="muted">يخرج العضو من كل أجهزته ويدخل بالكلمة الجديدة.</span>
                  </form>
                </td>
              </tr>
            </template>
            <tr v-if="!members.users.length"><td colspan="10" class="empty">لا يوجد أعضاء مطابقون</td></tr>
          </tbody>
        </table>
      </div>
      <p class="muted">الإيقاف والحظر يخرجان العضو من الموقع ويلغيان أوامره المفتوحة. الإيقاف مؤقت والحظر للمخالفين، وكلاهما يُرفع بزر "تفعيل".</p>
    </section>

    <AdminCompanies v-if="atab === 'companies'" />
    <AdminForum v-if="atab === 'forum'" />
    <AdminMaker v-if="atab === 'maker'" />
    <AdminPackages v-if="atab === 'packages'" />
    <AdminAssemblies v-if="atab === 'assemblies'" />

    <section v-show="atab === 'transfer'" class="panel pad">
      <h3>نقل ملكية الأسهم <span class="muted">من عضو إلى عضو، خارج السوق وبدون نقد</span></h3>
      <form class="row" @submit.prevent="doTransfer">
        <label>الشركة<select v-model="transfer.symbol" required @change="transferFree">
          <option v-for="c in data.companies" :key="c.symbol" :value="c.symbol">{{ c.name }} ({{ c.symbol }})</option></select></label>
        <label>المالك الحالي<select v-model="transfer.from" required @change="transferFree">
          <option v-for="u in members.users" :key="u.id" :value="u.id">{{ u.alias }} · {{ u.mobile }}</option></select></label>
        <label>المالك الجديد<select v-model="transfer.to" required>
          <option v-for="u in members.users" :key="u.id" :value="u.id" :disabled="u.id === transfer.from">{{ u.alias }} · {{ u.mobile }}</option></select></label>
        <label>عدد الأسهم<input v-model="transfer.qty" type="number" min="1" :max="transfer.free ?? undefined" step="1" required dir="ltr" /></label>
        <button class="primary">انقل الملكية</button>
      </form>
      <p v-if="transfer.free !== null" class="muted">الأسهم الحرة عند المالك الحالي في هذه الشركة: <b class="num">{{ count(transfer.free) }}</b></p>
      <p class="muted">تنتقل الأسهم بمتوسط تكلفتها إلى المالك الجديد. الأسهم المحجوزة في أوامر بيع والمرهونة للبنك لا تُنقل. كل نقل يُسجل في سجل التدقيق.</p>
    </section>

    <section v-show="atab === 'ipos'" class="panel pad">
      <h3>الاكتتابات</h3>
      <form class="row" @submit.prevent="createIpo">
        <label>الرمز<input v-model="ipo.symbol" required maxlength="8" class="sm" dir="ltr" /></label>
        <label class="grow">اسم الشركة<input v-model="ipo.name" required maxlength="100" /></label>
        <label>القطاع<input v-model="ipo.sector" maxlength="60" /></label>
        <label>سعر الطرح (ريال)<input v-model="ipo.price" type="number" min="0.01" step="0.01" required dir="ltr" /></label>
        <label>وحدة السعر<input v-model="ipo.tick" type="number" min="0.01" step="0.01" required dir="ltr" /></label>
        <label>الأسهم المطروحة<input v-model.number="ipo.offered" type="number" min="1" required dir="ltr" /></label>
        <label>حصة صانع السوق<input v-model.number="ipo.maker" type="number" min="0" required dir="ltr" /></label>
        <label>أقل كمية<input v-model.number="ipo.min" type="number" min="1" required dir="ltr" /></label>
        <label>أكبر كمية<input v-model.number="ipo.max" type="number" min="1" required dir="ltr" /></label>
        <label>مدة الاكتتاب (دقيقة)<input v-model.number="ipo.minutes" type="number" min="1" required dir="ltr" /></label>
        <button class="primary">إعلان الاكتتاب</button>
      </form>
      <table v-if="ipos.length">
        <thead><tr><th>الشركة</th><th>السعر</th><th>المطروح</th><th>المطلوب</th><th>المكتتبون</th><th>التغطية</th><th></th></tr></thead>
        <tbody>
          <tr v-for="i in ipos" :key="i.id">
            <td><b>{{ i.name }}</b><small class="num">{{ i.symbol }}</small></td>
            <td class="num">{{ money(i.price) }}</td><td class="num">{{ i.shares_offered }}</td>
            <td class="num">{{ i.requested }}</td><td class="num">{{ i.subscribers }}</td>
            <td class="num">{{ (i.coverage_bps / 100).toFixed(0) }}%</td>
            <td><button v-if="i.status === 'open'" class="primary small" @click="allocateIpo(i)">إغلاق وتخصيص وإدراج</button>
              <span v-else class="up">أُدرجت</span></td>
          </tr>
        </tbody>
      </table>
    </section>

    <section v-show="atab === 'news'" class="panel pad">
      <h3>نشر خبر</h3>
      <form class="row" @submit.prevent="publish">
        <label>الشركة<select v-model="news.symbol"><option v-for="c in data.companies" :key="c.symbol" :value="c.symbol">{{ c.name }}</option></select></label>
        <label class="grow">العنوان<input v-model="news.title" required maxlength="200" /></label>
        <label>نوع الخبر<select v-model="news.kind">
          <option value="up">خبر إيجابي (يرفع السعر)</option>
          <option value="down">خبر سلبي (ينزّل السعر)</option>
          <option value="none">خبر محايد (بدون أثر)</option>
        </select></label>
        <template v-if="news.kind !== 'none'">
          <label>{{ news.kind === 'up' ? 'نسبة الارتفاع %' : 'نسبة النزول %' }}<input v-model="news.impact" type="number" min="0.1" max="10" step="0.1" required dir="ltr" /></label>
          <label>خلال (دقيقة)<input v-model.number="news.minutes" type="number" min="1" max="1440" dir="ltr" /></label>
        </template>
        <label class="full">نص الإعلان (اختياري، يظهر في ملف الشركة)<textarea v-model="news.body" rows="3" maxlength="5000"></textarea></label>
        <button class="primary">نشر</button>
      </form>
      <p class="muted">الخبر الإيجابي يخلّي صانع السوق يرفع السهم بالنسبة المحددة تدريجيًا خلال المدة، والسلبي ينزّله. الحركة تتم بأوامر فعلية في السوق وضمن حدود اليوم.</p>
      <ul class="newslist">
        <li v-for="n in data.news" :key="n.id">
          <span :class="n.impact_bps > 0 ? 'up' : n.impact_bps < 0 ? 'down' : 'muted'">{{ n.impact_bps > 0 ? 'إيجابي' : n.impact_bps < 0 ? 'سلبي' : 'محايد' }}</span>
          {{ n.title }}
          <span class="num" :class="n.impact_bps > 0 ? 'up' : n.impact_bps < 0 ? 'down' : 'muted'">{{ (n.impact_bps / 100).toFixed(1) }}%</span></li>
      </ul>
    </section>
  </div>
  <p v-else class="empty">جارٍ التحميل…</p>
</template>
