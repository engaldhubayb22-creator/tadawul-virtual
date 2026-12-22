<script setup>
// General assemblies: what each board recommends, voting for holders of the
// share, results, and what the signed-in member is entitled to.
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { api, isoTime, money, qty, state, toast } from './store'

const emit = defineEmits(['open'])
const list = ref([])
const loaded = ref(false)
async function load() {
  try { list.value = (await api('GET', '/assemblies')).assemblies; loaded.value = true } catch (e) { if (!loaded.value) toast(e.message, 'bad') }
}
const timer = setInterval(() => { if (!document.hidden) load() }, 30000)
onMounted(load)
onBeforeUnmount(() => clearInterval(timer))

const KIND = { ordinary: 'جمعية عامة عادية', extraordinary: 'جمعية عامة غير عادية', board: 'قرار مجلس الإدارة' }
const STATUS = { voting: 'التصويت مفتوح', approved: 'تمت الموافقة', entitled: 'بانتظار التوزيع', done: 'تم التنفيذ', rejected: 'رُفضت التوصية',
  no_quorum: 'لم تنعقد', cancelled: 'سُحبت التوصية' }
const TONE = { voting: 'warn', approved: 'good', entitled: 'good', done: 'good', rejected: 'bad', no_quorum: 'bad', cancelled: 'bad' }
const ROUND = ['', 'الاجتماع الأول', 'الاجتماع الثاني', 'الاجتماع الثالث']
const CHOICES = [['yes', 'موافق'], ['no', 'غير موافق'], ['abstain', 'ممتنع']]
const stamp = (s) => (s ? new Date(Date.parse(isoTime(s))).toLocaleString('en-GB', {
  timeZone: state.market.timezone, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }) : '—')
const share = (part, whole) => (whole > 0 ? ((part * 100) / whole).toFixed(2) + '%' : '—')
const need = (a) => (a.kind === 'extraordinary' ? 'ثلاثة أرباع الأسهم الحاضرة' : 'أكثر من نصف الأسهم الحاضرة')

async function vote(a, choice) {
  if (!state.token) { state.showAuth = true; return }
  try {
    await api('POST', `/assemblies/${a.id}/vote`, { choice })
    toast('سُجل تصويتك. تستطيع تغييره حتى موعد الاجتماع', 'good')
    await load()
  } catch (e) { toast(e.message, 'bad') }
}
</script>

<template>
  <section class="panel">
    <h2>الجمعيات العامة <small>توصيات مجالس الإدارة بتوزيع الأرباح وأسهم المنحة، والتصويت عليها</small></h2>
    <p class="hint asm-note">
      التصويت لمالكي السهم، ووزن الصوت بعدد الأسهم المملوكة لحظة انعقاد الجمعية. أسهم المؤسسين والمحافظ الآلية لا تحضر ولا تصوّت.
      الأحقية لمن يملك السهم بنهاية تداول يوم انعقاد الجمعية.
    </p>
    <p v-if="loaded && !list.length" class="empty">لا توجد جمعيات معلنة حتى الآن</p>
    <article v-for="a in list" :key="a.id" class="asm">
      <header>
        <b class="asm-co" @click="emit('open', a.symbol)">{{ a.name }} <small class="num muted">{{ a.symbol }}</small></b>
        <span class="tag">{{ KIND[a.kind] }}</span>
        <span class="pill" :class="TONE[a.status]">{{ STATUS[a.status] }}</span>
      </header>
      <p class="asm-what">{{ a.what }}</p>
      <dl class="asm-facts">
        <template v-if="a.kind !== 'board'"><dt>موعد الجمعية</dt><dd><span class="num">{{ stamp(a.meeting_at) }}</span> <small v-if="a.round > 1" class="muted">{{ ROUND[a.round] }}</small></dd></template>
        <template v-if="a.eligible_on"><dt>الأحقية</dt><dd>مالكو السهم بنهاية تداول <span class="num">{{ a.eligible_on }}</span></dd></template>
        <template v-if="a.cash_per_share && a.pay_on"><dt>تاريخ التوزيع</dt><dd><span class="num">{{ a.pay_on }}</span></dd></template>
        <template v-if="a.kind !== 'board'">
          <dt>الحضور</dt>
          <dd><span class="num">{{ share(a.present, a.base) }}</span> من أسهم المساهمين
            <small v-if="a.status === 'voting'" class="muted">· النصاب المطلوب {{ a.quorum_bps ? (a.quorum_bps / 100) + '%' : 'أي عدد من الحاضرين' }}</small></dd>
        </template>
        <template v-if="a.yes != null && a.present > 0">
          <dt>نتيجة التصويت</dt>
          <dd>موافق <span class="num up">{{ share(a.yes, a.present) }}</span> · غير موافق <span class="num down">{{ share(a.no, a.present) }}</span>
            · ممتنع <span class="num">{{ share(a.abstain, a.present) }}</span> <small class="muted">· المطلوب {{ need(a) }}</small></dd>
        </template>
        <template v-if="a.new_price"><dt>تعديل السعر</dt><dd>من <span class="num">{{ money(a.old_price) }}</span> إلى <span class="num">{{ money(a.new_price) }}</span></dd></template>
        <template v-if="a.status === 'done' && a.cash_total"><dt>إجمالي الموزَّع</dt><dd><span class="num">{{ money(a.cash_total) }}</span></dd></template>
      </dl>
      <div v-if="a.status === 'voting'" class="asm-vote">
        <template v-if="a.my_shares > 0">
          <span>صوتك عن <b class="num">{{ qty(a.my_shares) }}</b> سهم:</span>
          <button v-for="[id, label] in CHOICES" :key="id" class="small" :class="{ on: a.my_vote === id, [id]: true }" @click="vote(a, id)">{{ label }}</button>
        </template>
        <span v-else-if="state.user" class="muted">لا تملك أسهمًا في الشركة. من يشتري السهم قبل موعد الجمعية يحق له التصويت.</span>
        <button v-else class="small" @click="state.showAuth = true">سجّل الدخول للتصويت</button>
      </div>
      <p v-if="a.my_due" class="asm-due">
        نصيبك عن <b class="num">{{ qty(a.my_due.qty) }}</b> سهم:
        <template v-if="a.my_due.cash"> أرباح نقدية <b class="num">{{ money(a.my_due.cash) }}</b> ريال ({{ a.my_due.paid ? 'أُودعت في حسابك' : 'تودع يوم التوزيع' }})</template>
        <template v-if="a.my_due.bonus"> · أسهم منحة <b class="num">{{ qty(a.my_due.bonus) }}</b></template>
        <template v-if="a.my_due.fraction_cash"> · قيمة كسر السهم <b class="num">{{ money(a.my_due.fraction_cash) }}</b> ريال</template>
      </p>
    </article>
  </section>
</template>
