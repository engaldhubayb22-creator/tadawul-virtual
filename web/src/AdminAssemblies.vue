<script setup>
// Admin as the board of directors: recommend a dividend or bonus shares and
// call the assembly, or declare an interim dividend without a vote.
import { computed, onMounted, reactive, ref } from 'vue'
import { api, isoTime, state, toast } from './store'

const list = ref([])
const pad = (n) => String(n).padStart(2, '0')
// Default meeting: three days from now at 19:00, as a local date-time field value.
function inDays(n) {
  const d = new Date(Date.now() + n * 86400000)
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}
const blank = () => ({ symbol: state.selected || '', cash: '', num: '', den: '', period: '', direct: false, day: inDays(3), time: '19:00', pay: '' })
const form = reactive(blank())
const kind = computed(() => (form.direct ? 'أرباح مرحلية بقرار مجلس الإدارة، بدون تصويت'
  : Number(form.num) > 0 ? 'جمعية عامة غير عادية: نصاب 50% ثم 25% ثم أي عدد، والموافقة بثلاثة أرباع الحاضرين'
    : 'جمعية عامة عادية: نصاب 25% ثم أي عدد، والموافقة بأكثر من نصف الحاضرين'))
const STATUS = { voting: 'التصويت مفتوح', approved: 'تمت الموافقة', entitled: 'بانتظار التوزيع', done: 'تم التنفيذ', rejected: 'مرفوضة',
  no_quorum: 'لم تنعقد', cancelled: 'مسحوبة' }
const stamp = (s) => new Date(Date.parse(isoTime(s))).toLocaleString('en-GB', {
  timeZone: state.market.timezone, month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })

async function load() {
  try { list.value = (await api('GET', '/assemblies')).assemblies } catch (e) { toast(e.message, 'bad') }
}
async function announce() {
  const body = { symbol: form.symbol.trim(), period: form.period || null, direct: form.direct }
  if (Number(form.cash) > 0) body.cash_per_share = Math.round(Number(form.cash) * 100)
  if (Number(form.num) > 0) { body.bonus_num = Number(form.num); body.bonus_den = Number(form.den) }
  // The meeting time is entered in the market's time (Riyadh, UTC+3).
  if (!form.direct) body.meeting_at = `${form.day}T${form.time}:00+03:00`
  if (form.pay) body.pay_on = form.pay
  try {
    await api('POST', '/admin/assemblies', body)
    toast(form.direct ? 'أُعلن التوزيع' : 'أُعلنت التوصية ودُعي المساهمون', 'good')
    Object.assign(form, blank())
    await load()
  } catch (e) { toast(e.message, 'bad') }
}
async function cancel(a) {
  if (!confirm(`سحب توصية ${a.name} وإلغاء الدعوة إلى الجمعية؟`)) return
  try { await api('POST', `/admin/assemblies/${a.id}/cancel`); await load() } catch (e) { toast(e.message, 'bad') }
}
onMounted(load)
</script>

<template>
  <section class="panel pad">
    <h3>توصية مجلس الإدارة <small class="muted">أنت هنا مجلس إدارة الشركة: توصي، والمساهمون يصوّتون</small></h3>
    <form class="row" @submit.prevent="announce">
      <label>رمز الشركة<input v-model="form.symbol" required dir="ltr" maxlength="4" placeholder="2010" /></label>
      <label>توزيع نقدي للسهم (ريال)<input v-model="form.cash" type="number" min="0" step="0.01" dir="ltr" placeholder="0.00" /></label>
      <label>الفترة<input v-model="form.period" maxlength="80" placeholder="عن النصف الثاني 2026" /></label>
      <label v-if="!form.direct">أسهم منحة: عدد الأسهم<input v-model="form.num" type="number" min="0" max="20" step="1" dir="ltr" placeholder="1" /></label>
      <label v-if="!form.direct">لكل كم سهم مملوك<input v-model="form.den" type="number" min="1" max="100" step="1" dir="ltr" placeholder="4" :required="Number(form.num) > 0" /></label>
      <label v-if="!form.direct">يوم الجمعية<input v-model="form.day" type="date" required dir="ltr" /></label>
      <label v-if="!form.direct">الساعة (توقيت الرياض)<input v-model="form.time" type="time" required dir="ltr" /></label>
      <label v-if="Number(form.cash) > 0">تاريخ التوزيع<input v-model="form.pay" type="date" dir="ltr" title="يترك فارغًا: بعد أسبوع من يوم الجمعية. الحد الأقصى 15 يومًا" /></label>
      <label class="check"><input v-model="form.direct" type="checkbox" /> أرباح مرحلية بدون جمعية</label>
      <button class="primary">{{ form.direct ? 'إعلان التوزيع' : 'إعلان التوصية والدعوة للجمعية' }}</button>
    </form>
    <p class="hint">{{ kind }}. النصاب والأغلبية يُحسبان على أسهم الأعضاء فقط، وأسهم المؤسسين والمحافظ الآلية لا تصوّت.
      عند الموافقة: الأحقية لمالكي السهم بنهاية يوم الجمعية، وأسهم المنحة تضاف ويعدَّل السعر قبل الجلسة التالية، والنقد يودع يوم التوزيع.</p>
    <div class="scroll"><table>
      <thead><tr><th>الشركة</th><th>التوصية</th><th>الموعد</th><th>الحضور</th><th>الحالة</th><th></th></tr></thead>
      <tbody>
        <tr v-for="a in list" :key="a.id">
          <td><b>{{ a.name }}</b> <small class="num muted">{{ a.symbol }}</small></td>
          <td>{{ a.what }}</td>
          <td class="num">{{ stamp(a.meeting_at) }}</td>
          <td class="num">{{ a.base > 0 ? ((a.present * 100) / a.base).toFixed(1) + '%' : '—' }}</td>
          <td>{{ STATUS[a.status] }}</td>
          <td><button v-if="a.status === 'voting'" class="ghost" @click="cancel(a)">سحب التوصية</button></td>
        </tr>
        <tr v-if="!list.length"><td colspan="6" class="empty">لا توجد جمعيات</td></tr>
      </tbody>
    </table></div>
  </section>
</template>
