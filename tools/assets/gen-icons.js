/**
 * Generates branded app icons/splash for HijaMarket from vector SVG sources,
 * writing PNGs straight into mobile-app/assets. Run: node gen-icons.js
 *
 * Brand: dark navy (#0a0d14 → #131a2a) with a blue→green upward chart mark.
 */
const path = require('path');
const sharp = require(path.join(__dirname, '..', 'e2e', 'node_modules', 'sharp'));

const OUT = path.join(__dirname, '..', '..', 'mobile-app', 'assets');

const BG0 = '#0a0d14';
const BG1 = '#131a2a';
const BLUE = '#4f8cff';
const GREEN = '#16c784';

// The chart "mark": faint candlesticks + a bold upward line with glowing nodes.
// Drawn in a 1024 viewBox, visually centered around (512,512).
function mark(scale = 1, cx = 512, cy = 512) {
  // points for the upward line (in a ~560px-wide area), trending up-right
  const pts = [
    [232, 700],
    [392, 560],
    [520, 624],
    [680, 392],
    [792, 300],
  ];
  const poly = pts.map((p) => p.join(',')).join(' ');
  const nodes = pts.map(([x, y], i) =>
    `<circle cx="${x}" cy="${y}" r="${i === pts.length - 1 ? 34 : 20}" fill="${i === pts.length - 1 ? GREEN : '#fff'}"/>`
  ).join('');

  // candlesticks behind
  const candle = (x, top, bot, oc, cc, color) =>
    `<rect x="${x - 6}" y="${top}" width="12" height="${bot - top}" rx="6" fill="${color}" opacity="0.35"/>
     <rect x="${x - 26}" y="${oc}" width="52" height="${cc - oc}" rx="10" fill="${color}" opacity="0.5"/>`;

  const candles = `
    ${candle(300, 470, 760, 540, 700, BLUE)}
    ${candle(470, 430, 700, 500, 640, GREEN)}
    ${candle(620, 300, 560, 360, 500, BLUE)}
  `;

  // Scale around the 512,512 centre via explicit translate-scale-translate
  // (librsvg does not honor the CSS `transform-origin` attribute), then offset.
  const tx = cx - 512, ty = cy - 512;
  const g = `
    <g transform="translate(${tx},${ty}) translate(512,512) scale(${scale}) translate(-512,-512)">
      ${candles}
      <polyline points="${poly}" fill="none" stroke="url(#line)" stroke-width="44"
        stroke-linecap="round" stroke-linejoin="round" filter="url(#glow)"/>
      ${nodes}
    </g>`;
  return g;
}

const defs = `
  <defs>
    <linearGradient id="bg" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0" stop-color="${BG1}"/>
      <stop offset="1" stop-color="${BG0}"/>
    </linearGradient>
    <linearGradient id="line" x1="0" y1="1" x2="1" y2="0">
      <stop offset="0" stop-color="${BLUE}"/>
      <stop offset="1" stop-color="${GREEN}"/>
    </linearGradient>
    <filter id="glow" x="-30%" y="-30%" width="160%" height="160%">
      <feGaussianBlur stdDeviation="10" result="b"/>
      <feMerge><feMergeNode in="b"/><feMergeNode in="SourceGraphic"/></feMerge>
    </filter>
  </defs>`;

// Full-bleed app icon (iOS masks corners itself)
const iconSVG = `
<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024" viewBox="0 0 1024 1024">
  ${defs}
  <rect width="1024" height="1024" fill="url(#bg)"/>
  ${mark(1)}
</svg>`;

// Android adaptive foreground — transparent, content kept inside the safe zone (~66%)
const adaptiveFgSVG = `
<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024" viewBox="0 0 1024 1024">
  ${defs}
  ${mark(0.62)}
</svg>`;

// Android adaptive background — solid brand gradient
const adaptiveBgSVG = `
<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024" viewBox="0 0 1024 1024">
  ${defs}
  <rect width="1024" height="1024" fill="url(#bg)"/>
</svg>`;

// Monochrome (Android themed icons) — white silhouette of the line on transparent
const monoSVG = `
<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024" viewBox="0 0 1024 1024">
  <g transform="translate(512,512) scale(0.62) translate(-512,-512)">
    <polyline points="232,700 392,560 520,624 680,392 792,300" fill="none"
      stroke="#ffffff" stroke-width="48" stroke-linecap="round" stroke-linejoin="round"/>
    <circle cx="792" cy="300" r="36" fill="#ffffff"/>
  </g>
</svg>`;

// Splash — transparent mark + wordmark, centred as a group (Expo composites
// this over the dark backgroundColor). Mark sits above the wordmark.
const splashSVG = `
<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024" viewBox="0 0 1024 1024">
  ${defs}
  ${mark(0.46, 512, 440)}
  <text x="512" y="640" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif"
    font-size="96" font-weight="800" fill="#111827" letter-spacing="1">HijaMarket</text>
  <text x="512" y="692" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif"
    font-size="30" font-weight="600" fill="#5b6675" letter-spacing="8">TRADING</text>
</svg>`;

const faviconSVG = `
<svg xmlns="http://www.w3.org/2000/svg" width="196" height="196" viewBox="0 0 1024 1024">
  ${defs}
  <rect width="1024" height="1024" rx="180" fill="url(#bg)"/>
  ${mark(0.86)}
</svg>`;

async function png(svg, file, size) {
  const buf = Buffer.from(svg);
  let img = sharp(buf);
  if (size) img = img.resize(size, size);
  await img.png().toFile(path.join(OUT, file));
  console.log('  ✓ ' + file);
}

(async () => {
  console.log('Writing branded assets to', OUT);
  await png(iconSVG, 'icon.png', 1024);
  await png(adaptiveFgSVG, 'android-icon-foreground.png', 1024);
  await png(adaptiveBgSVG, 'android-icon-background.png', 1024);
  await png(monoSVG, 'android-icon-monochrome.png', 1024);
  await png(splashSVG, 'splash-icon.png', 1024);
  await png(faviconSVG, 'favicon.png', 196);
  console.log('Done.');
})().catch((e) => { console.error(e); process.exit(1); });
