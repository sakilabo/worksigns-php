(() => {
  const root = document.querySelector('.activity');
  if (!root) return;
  const date = value => new Intl.DateTimeFormat('ja-JP', {timeZone:result.timeZone,month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hour12:false}).format(new Date(value));
  const label = value => {
    const parts = new Intl.DateTimeFormat('ja-JP',{timeZone:result.timeZone,day:'numeric',hour:'numeric',hourCycle:'h23'}).formatToParts(new Date(value));
    return `${Number(parts.find(part=>part.type==='day').value)}日 ${Number(parts.find(part=>part.type==='hour').value)}時`;
  };
  const value = number => number == null ? '—' : `${Math.round(number * 100)}%`;
  const said = (name, flag) => flag == null ? '' : ` · ${name} ${flag ? 'あり' : 'なし'}`;

  const result = JSON.parse(root.querySelector('[data-activity]').textContent);
  const grid = root.querySelector('[data-grid]');
  const perHour = 60 / result.bucketMinutes;
  const step = result.bucketMinutes * 60000;
  const buckets = new Map(result.buckets.map(bucket => [new Date(bucket.startAt).getTime(), bucket]));
  const lastHour = Math.floor(new Date(result.buckets.at(-1).startAt).getTime() / 3600000) * 3600000;
  const firstHour = lastHour - (result.hours - 1) * 3600000;
  for (let rowStart=firstHour; rowStart<=lastHour; rowStart+=24*3600000) {
    const rowEnd=Math.min(rowStart+23*3600000, lastHour);
    const line=document.createElement('div'); line.className='activity-row';
    const first=document.createElement('span'); first.className='activity-label'; first.textContent=label(rowStart); line.append(first);
    for(let hourStart=rowStart;hourStart<=rowEnd;hourStart+=3600000){
      const cell=document.createElement('div'); cell.className='activity-cell';
      cell.style.gridTemplateColumns=`repeat(${perHour},minmax(0,1fr))`;
      for(let start=hourStart;start<hourStart+3600000;start+=step){
        const bucket=buckets.get(start); const block=document.createElement('span'); block.className='activity-quarter'+(!bucket?' future':bucket.activeCount>0?' active':'');
        const description=`${date(start)}〜${date(start+step)} · `+(bucket?`キー ${bucket.keySamples} · その他 ${bucket.otherSamples} · CPU ${value(bucket.cpuMax)} · メモリ ${value(bucket.memoryMax)} · ストレージ ${value(bucket.storageMax)}${said('Codex', bucket.codexActive)}${said('Claude', bucket.claudeActive)}`:'まだ先の時間帯');
        block.title=description; block.tabIndex=0; block.setAttribute('role','img'); block.setAttribute('aria-label',description);
        block.addEventListener('focus',()=>root.querySelector('[data-detail]').textContent=description);
        block.addEventListener('click',()=>root.querySelector('[data-detail]').textContent=description); cell.append(block);
      }
      const hour=document.createElement('span'); hour.className='activity-hour'; hour.textContent=String(Number(new Intl.DateTimeFormat('ja-JP',{timeZone:result.timeZone,hour:'numeric',hourCycle:'h23'}).formatToParts(new Date(hourStart)).find(part=>part.type==='hour').value)); hour.setAttribute('aria-hidden','true'); cell.append(hour); line.append(cell);
    }
    const last=document.createElement('span'); last.className='activity-label activity-label-end'; last.textContent=label(rowEnd); line.append(last); grid.append(line);
  }
  // The fades at the edges show that the graph continues to that side.
  const scroll = root.querySelector('[data-scroll]');
  const fade = () => {
    scroll.parentElement.classList.toggle('more-left', scroll.scrollLeft > 1);
    scroll.parentElement.classList.toggle('more-right', scroll.scrollLeft + scroll.clientWidth < scroll.scrollWidth - 1);
  };
  scroll.addEventListener('scroll', fade, {passive:true});
  new ResizeObserver(fade).observe(scroll);
  const hours=result.buckets.length*result.bucketMinutes/60;
  root.querySelector('[data-detail]').textContent=`${hours}時間 · ${result.bucketMinutes}分単位 · 区画を選ぶと集計値を確認できます`;
})();
(() => {
  // The heat map of the activity, the days of the week in the rows and the time of the day in the columns, 30 minutes a column.
  // Each cell is the average of the active minutes in the slot, and its color is relative to the largest average.
  const root = document.querySelector('.activity-week');
  if (!root) return;
  const result = JSON.parse(root.querySelector('[data-activity-week]').textContent);
  const grid = root.querySelector('[data-week-grid]');
  const detail = root.querySelector('[data-week-detail]');
  const names = ['日', '月', '火', '水', '木', '金', '土'];
  const slots = 1440 / result.slotMinutes;
  const average = (day, slot) => result.counts[day][slot] ? result.minutes[day][slot] / result.counts[day][slot] : 0;
  const time = slot => { const minutes = slot * result.slotMinutes; return `${Math.floor(minutes / 60)}:${String(minutes % 60).padStart(2, '0')}`; };
  let max = 0;
  for (let day = 0; day < 7; day++) for (let slot = 0; slot < slots; slot++) max = Math.max(max, average(day, slot));
  const low = [40, 52, 58], high = [86, 173, 124];
  const color = ratio => `rgb(${low.map((value, i) => Math.round(value + (high[i] - value) * ratio)).join(',')})`;
  grid.style.setProperty('--week-slots', slots);
  const head = document.createElement('div'); head.className = 'week-row';
  head.append(document.createElement('span'));
  const perHour = 60 / result.slotMinutes;
  for (let slot = 0; slot < slots; slot += perHour) {
    const label = document.createElement('span'); label.className = 'week-hour'; label.style.gridColumn = `span ${perHour}`;
    label.textContent = String(slot / perHour); head.append(label);
  }
  grid.append(head);
  for (const day of [1, 2, 3, 4, 5, 6, 0]) {
    const line = document.createElement('div'); line.className = 'week-row';
    const label = document.createElement('span'); label.className = 'activity-label'; label.textContent = names[day]; line.append(label);
    for (let slot = 0; slot < slots; slot++) {
      const value = average(day, slot);
      const cell = document.createElement('span'); cell.className = 'week-cell';
      cell.style.background = color(max > 0 ? value / max : 0);
      const description = `${names[day]}曜 ${time(slot)}〜${time(slot + 1)} · 平均 ${value.toFixed(1)}分 · ${result.minutes[day][slot]}分 / ${result.counts[day][slot]}回`;
      cell.title = description; cell.tabIndex = 0; cell.setAttribute('role', 'img'); cell.setAttribute('aria-label', description);
      cell.addEventListener('focus', () => detail.textContent = description);
      cell.addEventListener('click', () => detail.textContent = description);
      line.append(cell);
    }
    grid.append(line);
  }
  const period = value => new Intl.DateTimeFormat('ja-JP', {timeZone:result.timeZone,year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hour12:false}).format(new Date(value));
  detail.textContent = (result.from ? `${period(result.from)}〜${period(result.to)} · ` : '') + `${result.slotMinutes}分単位 · 最大 ${max.toFixed(1)}分 · セルを選ぶと平均と合計を確認できます`;
})();
