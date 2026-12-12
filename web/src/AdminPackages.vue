<script setup>
// Admin: liquidity packages. Define what is on offer, and answer members'
// requests. Approving a request deposits the package's cash.
import { onMounted, reactive, ref } from 'vue'
import { api, isoTime, money, state, toast } from './store'

const data = ref({ packages: [], requests: [] })
const blank = () => ({ id: null, name: '', amount: '', price: '', note: '', active: true, sort: 0 })
const form = reactive(blank())
const STATUS = { pending: 'بانتظار الرد', approved: 'تم الإيداع', rejected: 'مرفوض' }
const stamp = (s) => (s ? new Date(Date.parse(isoTime(s))).toLocaleString('en-GB', {
  timeZone: state.market.timezone, day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '—')

async function load() {
  try { data.value = await api('GET', '/admin/packages') } catch (e) { toast(e.message, 'bad') }
}
function edit(p) {
  Object.assign(form, { id: p.id, name: p.name, amount: p.amount / 100, price: p.price / 100, note: p.note ?? '', active: p.active, sort: p.sort })
}
async function save() {
  const body = { name: form.name, amount: Math.round(Number(form.amount) * 100), price: Math.round(Number(form.price) * 100),
    note: form.note || null, active: form.active, sort: Number(form.sort) || 0 }
  try {
    await api(form.id ? 'PUT' : 'POST', '/admin/packages' + (form.id ? '/' + form.id : ''), body)
    toast(form.id ? 'حُفظت الباقة' : 'أُضيفت الباقة', 'good')
    Object.assign(form, blank())
    await load()
  } catch (e) { toast(e.message, 'bad') }
}
async function decide(r, action) {
  if (action === 'approve' && !confirm(`إيداع ${money(r.amount)} ريال افتراضي في حساب ${r.alias}؟`)) return
  try {
    await api('POST', '/admin/package-requests/' + r.id, { action })
    toast(action === 'approve' ? 'تم الإيداع' : 'رُفض الطلب', 'good')
    await load()
  } catch (e) { toast(e.message, 'bad') }
}
onMounted(load)
</script>

<template>
  <section class="panel pad">
    <h3>طلبات الباقات <span class="muted">{{ data.requests.filter((r) => r.status === 'pending').length }} بانتظار الرد</span></h3>
    <p class="muted">الموقع لا يستلم مدفوعات. وافق على الطلب بعد أن تستلم قيمة الباقة من العضو، فيُودَع المبلغ في حسابه.</p>
    <div class="scroll"><table>
      <thead><tr><th>العضو</th><th>الجوال</th><th>الباقة</th><th>السيولة</th><th>السعر</th><th>الطلب</th><th>الحالة</th><th></th></tr></thead>
      <tbody>
        <tr v-for="r in data.requests" :key="r.id">
          <td><b>{{ r.alias }}</b></td><td class="num muted">{{ r.mobile }}</td><td>{{ r.name }}</td>
          <td class="num">{{ money(r.amount) }}</td><td class="num">{{ money(r.price) }}</td>
          <td class="num muted">{{ stamp(r.created_at) }}</td><td :class="r.status === 'approved' ? 'up' : r.status === 'rejected' ? 'down' : ''">{{ STATUS[r.status] }}</td>
          <td><template v-if="r.status === 'pending'">
            <button class="small primary" @click="decide(r, 'approve')">موافقة وإيداع</button>
            <button class="small danger" @click="decide(r, 'reject')">رفض</button></template></td>
        </tr>
        <tr v-if="!data.requests.length"><td colspan="8" class="empty">لا توجد طلبات</td></tr>
      </tbody>
    </table></div>
  </section>

  <section class="panel pad">
    <h3>الباقات</h3>
    <form class="row" @submit.prevent="save">
      <label>اسم الباقة<input v-model="form.name" required maxlength="60" /></label>
      <label>السيولة الممنوحة (ريال افتراضي)<input v-model="form.amount" type="number" min="1" step="0.01" required dir="ltr" /></label>
      <label>السعر على العضو (ريال)<input v-model="form.price" type="number" min="0" step="0.01" required dir="ltr" /></label>
      <label>ملاحظة تظهر للعضو<input v-model="form.note" maxlength="200" placeholder="مثل طريقة الدفع" /></label>
      <label>الترتيب<input v-model.number="form.sort" type="number" min="0" max="1000" dir="ltr" class="narrow" /></label>
      <label class="check"><input v-model="form.active" type="checkbox" /> معروضة للأعضاء</label>
      <button class="primary small">{{ form.id ? 'حفظ التعديل' : 'إضافة باقة' }}</button>
      <button v-if="form.id" type="button" class="small" @click="Object.assign(form, blank())">إلغاء</button>
    </form>
    <div class="scroll"><table>
      <thead><tr><th>الباقة</th><th>السيولة</th><th>السعر</th><th>ملاحظة</th><th>الحالة</th><th></th></tr></thead>
      <tbody>
        <tr v-for="p in data.packages" :key="p.id">
          <td><b>{{ p.name }}</b></td><td class="num">{{ money(p.amount) }}</td><td class="num">{{ money(p.price) }}</td>
          <td class="muted">{{ p.note }}</td><td :class="p.active ? 'up' : 'muted'">{{ p.active ? 'معروضة' : 'موقوفة' }}</td>
          <td><button class="small" @click="edit(p)">تعديل</button></td>
        </tr>
        <tr v-if="!data.packages.length"><td colspan="6" class="empty">لم تُضف باقات بعد</td></tr>
      </tbody>
    </table></div>
  </section>
</template>
