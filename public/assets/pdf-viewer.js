// Pratinjau PDF dengan PDF.js (tanpa build step). Halaman dirender saat mendekati layar
// agar dokumen besar tetap ringan di HP siswa.
import * as pdfjs from './vendor/pdfjs/pdf.min.js';

for (const box of document.querySelectorAll('.pdf-viewer[data-pdf-src]')) {
  pdfjs.GlobalWorkerOptions.workerSrc = box.dataset.worker;
  const status = box.querySelector('.pdf-status');
  let doc;
  try {
    doc = await pdfjs.getDocument({ url: box.dataset.pdfSrc, withCredentials: true, isEvalSupported: false }).promise;
  } catch (e) {
    status.textContent = 'Pratinjau gagal dimuat. Silakan unduh file.';
    continue;
  }
  status.textContent = doc.numPages + ' halaman';
  const ratio = Math.min(window.devicePixelRatio || 1, 2);

  const render = async (canvas) => {
    const page = await doc.getPage(Number(canvas.dataset.page));
    const base = page.getViewport({ scale: 1 });
    const width = Math.min(box.clientWidth - 16, 1000);
    const viewport = page.getViewport({ scale: (width / base.width) * ratio });
    canvas.width = viewport.width;
    canvas.height = viewport.height;
    canvas.style.width = Math.round(viewport.width / ratio) + 'px';
    await page.render({ canvasContext: canvas.getContext('2d'), viewport }).promise;
    page.cleanup();
  };

  const io = new IntersectionObserver((entries) => {
    for (const en of entries) {
      if (en.isIntersecting) {
        io.unobserve(en.target);
        render(en.target).catch(() => {});
      }
    }
  }, { rootMargin: '600px 0px' });

  const first = await doc.getPage(1);
  const vp = first.getViewport({ scale: 1 });
  for (let i = 1; i <= doc.numPages; i++) {
    const c = document.createElement('canvas');
    c.dataset.page = String(i);
    c.setAttribute('aria-label', 'Halaman ' + i);
    // Placeholder seukuran halaman pertama agar scroll stabil sebelum dirender.
    c.width = vp.width; c.height = vp.height;
    box.appendChild(c);
    io.observe(c);
  }
}
