import {useEffect, useRef} from 'react';
import {useLocation, useNavigate} from 'react-router-dom';

export function useQuickCreate(open:()=>void) {
  const location = useLocation();
  const navigate = useNavigate();
  const handled = useRef<string | null>(null);

  useEffect(()=>{
    const params = new URLSearchParams(location.search);
    if (params.get('create') !== '1') {
      handled.current = null;
      return;
    }
    // Opening a dialog can synchronously rerender before the router commits
    // the URL replacement. Consume this navigation before touching form state.
    if (handled.current === location.key) return;
    handled.current = location.key;
    params.delete('create');
    navigate({pathname:location.pathname,search:params.toString()},{replace:true});
    open();
  },[location.key, location.pathname, location.search, navigate, open]);
}
