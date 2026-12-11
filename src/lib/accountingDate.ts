/** Civil accounting date in Cairo; event timestamps remain UTC ISO timestamps. */
export function cairoDate(date:Date = new Date()):string {
  const parts = new Intl.DateTimeFormat('en', {timeZone:'Africa/Cairo',calendar:'gregory',numberingSystem:'latn',
    year:'numeric',month:'2-digit',day:'2-digit'}).formatToParts(date);
  const value = (type:string)=>parts.find(p=>p.type===type)!.value;
  return value('year')+'-'+value('month')+'-'+value('day');
}
