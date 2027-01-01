'use strict';

const arabic = new URLSearchParams(window.location.search).get('language') === 'ar';
const title = document.querySelector('#title');
const message = document.querySelector('#message');
const detail = document.querySelector('#detail');
const action = document.querySelector('#action');

/** Returns the local 24 hour time stored with a successful close. */
function closedTime(timestamp) {
  const date = new Date(timestamp * 1000);
  return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
}

/** Shows only fixed localized text for a validated state returned by the main process. */
function render(state) {
  const copy = {
    closing: {
      title: ['The shop is closing', 'جارٍ إغلاق المتجر'],
      message: ['This can take a few minutes if a backup is being saved. Do not turn this PC off.', 'قد يستغرق ذلك بضع دقائق إذا كانت هناك نسخة احتياطية قيد الحفظ. لا تُطفئوا هذا الحاسوب.']
    },
    closed: {
      title: ['The shop is closed', 'المتجر مغلق'],
      message: [`The database closed cleanly at ${closedTime(state.closedTime)}.`, `أُغلقت قاعدة البيانات بشكل سليم عند الساعة ${closedTime(state.closedTime)}.`],
      detail: state.showPowerOff
        ? ['This PC turns off in 60 seconds.', 'سيُطفأ هذا الحاسوب خلال 60 ثانية.']
        : ['', ''],
      button: ['Open the shop', 'فتح المتجر'],
      action: 'open'
    },
    refused: {
      title: ['The shop was not closed', 'لم يُغلق المتجر'],
      message: ['The shop is still open. An update may be running. Try again later.', 'المتجر ما زال مفتوحًا، وقد يكون هناك تحديث قيد التنفيذ. حاولوا لاحقًا.'],
      button: ['Back to the shop', 'العودة إلى المتجر'],
      action: 'back'
    },
    failed: {
      title: ['The shop did not close cleanly', 'لم يكتمل الإغلاق بشكل سليم'],
      message: ['This PC stays on and the data is kept. Tell the administrator.', 'بقي هذا الحاسوب قيد التشغيل والبيانات محفوظة. أبلغوا المسؤول.'],
      button: ['Open the shop', 'فتح المتجر'],
      action: 'open'
    },
    starting: {
      title: ['The shop is opening', 'جارٍ فتح المتجر'],
      message: ['', '']
    },
    'open-failed': {
      title: ['The shop could not be opened', 'تعذر فتح المتجر'],
      message: ['Tell the administrator.', 'أبلغوا المسؤول.'],
      button: ['Open the shop', 'فتح المتجر'],
      action: 'open'
    },
    'no-answer': {
      title: ['Closing did not start', 'لم يبدأ الإغلاق'],
      message: ["Sign in to the shop's Windows account first, then try again.", 'سجّلوا الدخول إلى حساب المتجر في Windows أولًا، ثم حاولوا مرة أخرى.'],
      button: ['Back to the shop', 'العودة إلى المتجر'],
      action: 'back'
    }
  }[state.state] || null;

  if (!copy) return;
  document.documentElement.lang = arabic ? 'ar' : 'en';
  document.documentElement.dir = arabic ? 'rtl' : 'ltr';
  title.textContent = arabic ? copy.title[1] : copy.title[0];
  message.textContent = arabic ? copy.message[1] : copy.message[0];
  const detailText = copy.detail ? (arabic ? copy.detail[1] : copy.detail[0]) : '';
  detail.textContent = detailText;
  detail.hidden = detailText === '';
  action.hidden = !copy.button;
  if (copy.button) {
    action.textContent = arabic ? copy.button[1] : copy.button[0];
    if (state.state === 'open-failed') action.disabled = false;
  }
  action.dataset.action = copy.action || '';
}

/** Refreshes the screen from fixed progress states without displaying file contents. */
async function refreshState() {
  try {
    render(await window.closedShop.state());
  } catch {
    // The page is closing because the shop window has been restored.
  }
}

action.addEventListener('click', async () => {
  action.disabled = true;
  try {
    const started = action.dataset.action === 'open'
      ? await window.closedShop.open()
      : await window.closedShop.back();
    if (!started) {
      action.disabled = false;
      await refreshState();
    }
  } catch {
    action.disabled = false;
  }
});

void refreshState();
window.setInterval(refreshState, 1000);
