type Setting = (key: string, fallback?: string) => string;

export function venueMap(get: Setting): string | null {
  const embed = get('map_embed_url').trim();
  if (embed) {
    try {
      const url = new URL(embed);
      if (url.protocol === 'https:' && ['www.google.com','maps.google.com','www.google.com.eg'].includes(url.hostname)
        && !url.port && !url.username && !url.password && /^\/maps(?:\/embed(?:\/|$)|\/?$)/.test(url.pathname)
        && !embed.includes('3453.123456789')) return url.href;
    } catch { /* Use coordinates only if the organizer supplied both. */ }
  }
  const latitude = get('map_latitude').trim(), longitude = get('map_longitude').trim();
  if (![latitude, longitude].every(n => /^-?\d+(?:\.\d+)?$/.test(n)) || Math.abs(Number(latitude)) > 90 || Math.abs(Number(longitude)) > 180) return null;
  const zoom = Number(get('map_zoom'));
  const query = new URLSearchParams({ q: latitude + ',' + longitude, z: String(Number.isInteger(zoom) && zoom > 0 && zoom <= 21 ? zoom : 15), output: 'embed' });
  return 'https://www.google.com/maps?' + query;
}
