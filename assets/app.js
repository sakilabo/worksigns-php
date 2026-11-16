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
