import {toast} from '@/hooks/use-toast';

export function webUrl(value?:string) {
  try {
    const url = new URL(value || '');
    return ['http:', 'https:'].includes(url.protocol) && !url.username && !url.password ? url.href : null;
  } catch { return null; }
}

export async function copyLink(value?:string) {
  const url = webUrl(value);
  if (!url) {
    toast({title:'No valid link available', variant:'destructive'});
    return;
  }
  try {
    await navigator.clipboard.writeText(url);
    toast({title:'Link copied'});
  } catch {
    toast({title:'Link could not be copied', description:'Allow clipboard access or copy the link manually.', variant:'destructive'});
  }
}

export function openWebLink(value?:string) {
  const url = webUrl(value);
  if (url) window.open(url, '_blank', 'noopener,noreferrer');
  else toast({title:'No valid website link available', variant:'destructive'});
}
