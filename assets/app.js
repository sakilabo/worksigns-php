(() => {
  const root = document.querySelector('.activity');
  if (!root) return;
  const date = value => new Intl.DateTimeFormat('ja-JP', {timeZone:'Asia/Tokyo',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hour12:false}).format(new Date(value));
  const label = value => {
    const parts = new Intl.DateTimeFormat('ja-JP',{timeZone:'Asia/Tokyo',day:'numeric',hour:'numeric',hourCycle:'h23'}).formatToParts(new Date(value));
    return `${Number(parts.find(part=>part.type==='day').value)}日 ${Number(parts.find(part=>part.type==='hour').value)}時`;
  };
  const value = number => number == null ? '—' : `${Math.round(number * 100)}%`;
  const said = (name, flag) => flag == null ? '' : ` · ${name} ${flag ? 'あり' : 'なし'}`;

  const result = JSON.parse(root.querySelector('[data-activity]').textContent);
  const grid = root.querySelector('[data-grid]');
  const perHour = 60 / result.bucketMinutes;
  const perRow = 24 * perHour;
  for (let offset=0; offset<result.buckets.length; offset+=perRow) {
    const buckets=result.buckets.slice(offset, offset+perRow);
    if (!buckets.length) continue;
    const line=document.createElement('div'); line.className='activity-row';
    const first=document.createElement('span'); first.className='activity-label'; first.textContent=label(buckets[0].startAt); line.append(first);
    for(let i=0;i<buckets.length;i+=perHour){
      const group=buckets.slice(i,i+perHour); const cell=document.createElement('div'); cell.className='activity-cell';
      cell.style.gridTemplateColumns=`repeat(${group.length},minmax(0,1fr))`;
      for(const bucket of group){
        const active=bucket.activeCount>0; const block=document.createElement('span'); block.className='activity-quarter'+(active?' active':'');
        const end=new Date(new Date(bucket.startAt).getTime()+result.bucketMinutes*60000);
        const description=`${date(bucket.startAt)}〜${date(end)} · キー ${bucket.keySamples} · その他 ${bucket.otherSamples} · CPU ${value(bucket.cpuMax)} · メモリ ${value(bucket.memoryMax)} · ストレージ ${value(bucket.storageMax)}${said('Codex', bucket.codexActive)}${said('Claude', bucket.claudeActive)}`;
        block.title=description; block.tabIndex=0; block.setAttribute('role','img'); block.setAttribute('aria-label',description);
        block.addEventListener('focus',()=>root.querySelector('[data-detail]').textContent=description);
        block.addEventListener('click',()=>root.querySelector('[data-detail]').textContent=description); cell.append(block);
      }
      const hour=document.createElement('span'); hour.className='activity-hour'; hour.textContent=String(new Date(group[0].startAt).toLocaleString('ja-JP',{timeZone:'Asia/Tokyo',hour:'numeric',hourCycle:'h23'})); hour.setAttribute('aria-hidden','true'); cell.append(hour); line.append(cell);
    }
    const last=document.createElement('span'); last.className='activity-label activity-label-end'; last.textContent=label(buckets[Math.max(0,buckets.length-perHour)].startAt); line.append(last); grid.append(line);
  }
  const hours=result.buckets.length*result.bucketMinutes/60;
  root.querySelector('[data-detail]').textContent=`${hours}時間 · ${result.bucketMinutes}分単位 · 区画を選ぶと集計値を確認できます`;
})();
