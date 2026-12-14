// Bound the decode before handling a large print export. Small and animated assets pass through.
export async function prepareLogo(file: File): Promise<File> {
  if (file.type !== 'image/png') return file;
  const header = new DataView(await file.slice(0, 24).arrayBuffer());
  if (header.byteLength < 24 || header.getUint32(0) !== 0x89504e47 ||
      header.getUint32(4) !== 0x0d0a1a0a || header.getUint32(12) !== 0x49484452) {
    throw new Error('Invalid PNG. Export the logo as a transparent PNG.');
  }
  const width = header.getUint32(16), height = header.getUint32(20);
  if (!width || !height || width > 12000 || height > 12000 || width * height > 50000000) {
    throw new Error('This canvas is too large. Export a horizontal logo up to 2048 pixels wide.');
  }
  if (width <= 10000 && height <= 10000 && width * height <= 16000000) return file;
  const scale = Math.min(2048 / width, 2048 / height);
  const bitmap = await createImageBitmap(file, {
    resizeWidth: Math.max(1, Math.round(width * scale)),
    resizeHeight: Math.max(1, Math.round(height * scale)),
    resizeQuality: 'high'
  });
  try {
    const canvas = document.createElement('canvas');
    canvas.width = bitmap.width;
    canvas.height = bitmap.height;
    const ctx = canvas.getContext('2d');
    if (!ctx) throw new Error('Unable to prepare the logo. Export a smaller PNG.');
    ctx.drawImage(bitmap, 0, 0);
    const {data} = ctx.getImageData(0, 0, canvas.width, canvas.height);
    let left = canvas.width, top = canvas.height, right = -1, bottom = -1;
    for (let y = 0; y < canvas.height; y++) {
      for (let x = 0; x < canvas.width; x++) {
        if (!data[(y * canvas.width + x) * 4 + 3]) continue;
        left = Math.min(left, x);
        top = Math.min(top, y);
        right = Math.max(right, x);
        bottom = Math.max(bottom, y);
      }
    }
    if (right < 0) throw new Error('This PNG is entirely transparent.');
    const cropped = ctx.getImageData(left, top, right - left + 1, bottom - top + 1);
    canvas.width = cropped.width;
    canvas.height = cropped.height;
    ctx.putImageData(cropped, 0, 0);
    const blob = await new Promise<Blob | null>(resolve => canvas.toBlob(resolve, 'image/png'));
    if (!blob || blob.size > 5 * 1024 * 1024) throw new Error('Export a smaller PNG under 5 MB.');
    return new File([blob], 'logo.png', {type:'image/png'});
  } finally {
    bitmap.close();
  }
}
