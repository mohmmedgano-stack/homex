import QRCode from 'qrcode';
import JsBarcode from 'jsbarcode';

/**
 * Sticker labels for the barcode station.
 * Two styles:
 *  - 'barcode': a line barcode (Code 128) across the sticker with the code in bold underneath, like the boxes from
 *    the factory. Any USB/Bluetooth barcode scanner reads it.
 *  - 'qr': the square QR with the product name and price beside it (the original style).
 */

export type LabelStyle = 'barcode' | 'qr';
export type Label = { code: string; name: string; price: number | null };
export const LABEL_SIZES: Record<string, { label: string; w: number; h: number; sheet?: boolean }> = {
  '40x25': { label: 'استيكر 40×25 مم', w: 40, h: 25 },
  '50x30': { label: 'استيكر 50×30 مم', w: 50, h: 30 },
  '60x40': { label: 'استيكر 60×40 مم', w: 60, h: 40 },
  a4: { label: 'ورق A4 استيكر (24 في الصفحة)', w: 70, h: 37, sheet: true },
};

const esc = (s: string) => String(s || '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c] as string));
const fmt = (n: number) => `${Math.round(n).toLocaleString('en-US')} ج.م`;

/** Code 128 bars as an SVG that stretches to whatever box it's put in (bars only; the text is drawn separately, bigger and bolder). */
export function barcodeSvg(code: string): string {
  const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  JsBarcode(svg, code, { format: 'CODE128', displayValue: false, margin: 0, width: 2, height: 100, background: 'transparent' });
  const w = svg.getAttribute('width')?.replace('px', '') || '200';
  const h = svg.getAttribute('height')?.replace('px', '') || '100';
  svg.setAttribute('viewBox', `0 0 ${w} ${h}`);
  svg.setAttribute('preserveAspectRatio', 'none');
  svg.setAttribute('shape-rendering', 'crispEdges');
  svg.removeAttribute('width');
  svg.removeAttribute('height');
  svg.removeAttribute('style');
  return svg.outerHTML;
}

export const qrSvg = (code: string) => QRCode.toString(code, { type: 'svg', margin: 0, errorCorrectionLevel: 'M' });

/** The full print document (one sticker per label). */
export async function labelsDocument(labels: Label[], size: string, style: LabelStyle): Promise<string> {
  const S = LABEL_SIZES[size] || LABEL_SIZES['40x25'];
  const big = S.w >= 50;
  const page = S.sheet
    ? `@page{size:A4;margin:8mm 5mm} body{display:grid;grid-template-columns:repeat(3,${S.w}mm);grid-auto-rows:${S.h}mm;justify-content:center}`
    : `@page{size:${S.w}mm ${S.h}mm;margin:0} .lb{page-break-after:always;break-after:page}`;
  let css: string, html: string;

  if (style === 'barcode') {
    const bars = new Map<string, string>();
    for (const l of labels) if (!bars.has(l.code)) bars.set(l.code, barcodeSvg(l.code));
    const pad = 2;                                     // mm around the sticker
    const inner = S.w - pad * 2;
    // Bold code under the bars, as large as fits the width (Arial bold ≈ 0.62em per character)
    const codePt = (code: string) => Math.min(big ? 15 : 12, inner / (code.length * 0.7 * 0.3528)).toFixed(2);
    html = labels.map((l) => {
      const top = l.price != null ? `<div class="h"><span class="n">${esc(l.name)}</span><b>${fmt(l.price)}</b></div>` : '';
      return `<div class="lb">${top}<div class="b">${bars.get(l.code)}</div><div class="c" style="font-size:${codePt(l.code)}pt">${esc(l.code)}</div></div>`;
    }).join('');
    css = `
      .lb{width:${S.w}mm;height:${S.h}mm;padding:${pad}mm ${pad + 1}mm;display:flex;flex-direction:column;justify-content:center;gap:0.8mm;overflow:hidden}
      .h{display:flex;justify-content:space-between;align-items:baseline;gap:2mm;font-size:${big ? 8 : 6.5}pt;line-height:1.1;white-space:nowrap}
      .h .n{overflow:hidden;text-overflow:ellipsis;min-width:0} .h b{flex:none}
      .b{flex:1;min-height:6mm;max-height:${big ? 16 : 13}mm} .b svg{width:100%;height:100%;display:block}
      .c{font-family:Arial,Helvetica,sans-serif;font-weight:bold;direction:ltr;text-align:center;white-space:nowrap;line-height:1;letter-spacing:.04em}`;
  } else {
    const qrs = new Map<string, string>();
    for (const l of labels) if (!qrs.has(l.code)) qrs.set(l.code, await qrSvg(l.code));
    const line = big ? 4.6 : 3.8;
    const qr = S.h - 3 - line;
    const codeFont = (code: string) => Math.min(big ? 10 : 8, (S.w - 3) / (code.length * 0.6 * 0.3528)).toFixed(2);
    html = labels.map((l) => `<div class="lb"><div class="q">${qrs.get(l.code)}</div><div class="t">
      <div class="n">${esc(l.name)}</div>${l.price != null ? `<div class="p">${fmt(l.price)}</div>` : ''}
    </div><div class="c" style="font-size:${codeFont(l.code)}pt">${esc(l.code)}</div></div>`).join('');
    css = `
      .lb{width:${S.w}mm;height:${S.h}mm;padding:1.5mm;display:grid;grid-template-columns:${qr}mm 1fr;grid-template-rows:${qr}mm ${line}mm;column-gap:1.5mm;overflow:hidden}
      .q{width:${qr}mm;height:${qr}mm} .q svg{width:100%;height:100%;display:block}
      .t{min-width:0;display:flex;flex-direction:column;justify-content:center;gap:0.8mm;text-align:right;overflow:hidden}
      .n{font-size:${big ? 9 : 7}pt;font-weight:bold;line-height:1.15;max-height:${big ? '4.6em' : '3.45em'};overflow:hidden}
      .p{font-size:${big ? 11 : 8.5}pt;font-weight:bold;white-space:nowrap}
      .c{grid-column:1 / -1;align-self:end;font-family:Consolas,'Courier New',monospace;font-weight:bold;direction:ltr;text-align:center;white-space:nowrap;line-height:1;letter-spacing:0}`;
  }

  return `<!doctype html><html dir="rtl" lang="ar"><head><meta charset="utf-8"><title>${style === 'barcode' ? 'باركود' : 'أكواد QR'}</title><style>
    *{box-sizing:border-box} body{margin:0;font-family:Tahoma,Arial,sans-serif;color:#000;-webkit-print-color-adjust:exact;print-color-adjust:exact} ${page}${css}
  </style></head><body>${html}<script>window.onload=function(){setTimeout(function(){window.print()},250)}<\/script></body></html>`;
}

/** Opens the print window. Call it straight from the click: browsers block windows opened after an await. */
export async function printLabels(labels: Label[], size: string, style: LabelStyle): Promise<boolean> {
  const w = window.open('', '_blank', 'width=640,height=720');
  if (!w) return false;
  w.document.write('<p style="font-family:Tahoma;padding:20px">بيجهّز الأكواد…</p>');
  const doc = await labelsDocument(labels, size, style);
  w.document.open();
  w.document.write(doc);
  w.document.close();
  return true;
}
