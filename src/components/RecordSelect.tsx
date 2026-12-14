import { useEffect, useState, type SelectHTMLAttributes } from 'react';
import { api } from '@/crm/api';

export type Choice = { id: number | string; name: string };
type Page<T> = { data: T[]; last_page: number };

// A selection must always belong to the current query, even after switching exhibitions.
export function useOptions<T>(path: string) {
  const [state, setState] = useState<{path:string; rows:T[]; error?:boolean}>();
  const [attempt, retry] = useState(0);
  useEffect(() => {
    if (!path) { setState(undefined); return; }
    let live = true;
    setState(undefined);
    async function load() {
      const rows: T[] = [];
      for (let page = 1; live; page++) {
        const result = await api<Page<T>>(path + (path.includes('?') ? '&' : '?') + 'page=' + page);
        if (!live) return;
        rows.push(...result.data);
        if (!(page < result.last_page)) break;
      }
      if (live) setState({path, rows});
    }
    load().catch(() => { if (live) setState({path, rows:[], error:true}); });
    return () => { live = false; };
  }, [path, attempt]);
  const current = state?.path === path ? state : undefined;
  return { rows: current?.rows ?? [], loading: !!path && !current, error: current?.error, retry: () => retry(n => n+1) };
}

type Props = SelectHTMLAttributes<HTMLSelectElement> & {
  options: Choice[];
  placeholder: string;
  loading?: boolean;
  error?: boolean;
  retry?: () => void;
};
export function Choices({ options, placeholder, loading, error, retry, ...props }: Props) {
  const label = props['aria-label'] || placeholder;
  const seen = new Set<string>(), duplicates = new Set<string>();
  for (const option of options) {
    if (seen.has(option.name)) duplicates.add(option.name);
    seen.add(option.name);
  }
  return <>
    <select aria-label={props.id ? undefined : label} className="flex h-10 w-full min-w-0 rounded-md border border-input bg-background px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-60" {...props} disabled={props.disabled || loading || error}>
      <option value="">{loading ? 'Loading…' : error ? 'Unable to load choices' : placeholder}</option>
      {options.map(row => <option key={row.id} value={row.id} data-name={row.name}>{row.name}{duplicates.has(row.name) ? ' · #'+row.id : ''}</option>)}
      {!loading && !error && !options.length && <option disabled>No available records</option>}
    </select>
    {error && retry && <button type="button" className="text-sm underline" onClick={retry}>Retry {label}</button>}
  </>;
}

type RecordRow = Choice & { client_id_label?:string; start_date?:string; status?:string; role?:string };
export function RecordSelect({resource, activeOnly, salesOnly, ...props}: Omit<Props,'options'> & {
  resource:'exhibitions'|'deals'|'clients'|'users'; activeOnly?:boolean; salesOnly?:boolean;
}) {
  const {rows,...state} = useOptions<RecordRow>('records/'+resource+'?per_page=100'+(activeOnly?'&status=active':''));
  const options = rows.filter(r=>!salesOnly || ["sales","super_admin","management"].includes(r.role||"") || String(r.id)===String(props.value)).map(r => ({id:r.id, name:[r.name,r.client_id_label,r.start_date?.slice(0,10)].filter(Boolean).join(' · ')}));
  return <Choices {...props} {...state} options={options}/>;
}
