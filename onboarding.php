<?php
declare(strict_types=1);
// ============================================================
//  onboarding.php — Bienvenida de 3 pantallas (primera visita)
//  Se incluye en index.php y elegir-ciudad.php. Se muestra una sola vez por navegador
//  (localStorage "pd_onb"); "¿Cómo funciona?" la vuelve a abrir con window.verIntro().
//  Fotos: img/onb-1..3.webp (600×800, livianas). Se muestran en blanco y negro, sin tinte de color.
// ============================================================
// Logo de la marca arriba a la izquierda de cada foto (frente a "Saltar"). Decorativo: el diálogo ya se llama "Bienvenida a ESTOY padel".
$logoOnb = LOGO_URL !== ''
    ? '<img class="onb-logo" src="' . htmlspecialchars(LOGO_URL, ENT_QUOTES, 'UTF-8') . '" alt="" aria-hidden="true">'
    : '<span class="onb-logo" aria-hidden="true">' . marcaHtml() . '</span>';
?>
<div class="onb" id="onb" role="dialog" aria-modal="true" aria-label="Bienvenida a ESTOY padel" hidden>
  <button type="button" class="onb-skip" id="onbSkip">Saltar</button>
  <div class="onb-track" id="onbTrack">
    <section class="onb-s s1" aria-roledescription="pantalla" aria-label="1 de 3">
      <div class="onb-art"><img class="onb-foto" data-src="img/onb-1.webp?v=3" alt="" width="600" height="800" decoding="async"><?= $logoOnb ?>
      </div>
      <div class="onb-txt">
        <span class="onb-k"><?= marcaHtml() ?></span>
        <h2>Te conectamos</h2>
        <p>Unimos a los clubes que tienen un partido armado y les falta gente con los jugadores que tienen ganas de jugar <b>hoy o mañana</b>.</p>
      </div>
    </section>
    <section class="onb-s s2" aria-roledescription="pantalla" aria-label="2 de 3">
      <div class="onb-art"><img class="onb-foto" data-src="img/onb-2.webp?v=2" alt="" width="600" height="800" decoding="async"><?= $logoOnb ?>
      </div>
      <div class="onb-txt">
        <span class="onb-k">Para jugadores</span>
        <h2>Levantá la mano</h2>
        <p>Decí cuándo podés y tu nivel, solo o con tu pareja. Te escriben por WhatsApp para confirmarte.</p>
      </div>
    </section>
    <section class="onb-s s3" aria-roledescription="pantalla" aria-label="3 de 3">
      <div class="onb-art"><img class="onb-foto" data-src="img/onb-3.webp?v=2" alt="" width="600" height="800" decoding="async"><?= $logoOnb ?>
      </div>
      <div class="onb-txt">
        <span class="onb-k">Para clubes</span>
        <h2>¿Te falta uno?</h2>
        <p>Tu partido ya está armado: publicalo, pasá el link y elegí a quién sumar de los que se anotan.</p>
      </div>
    </section>
  </div>
  <div class="onb-foot">
    <div class="onb-dots" id="onbDots" aria-hidden="true"><i class="on"></i><i></i><i></i></div>
    <button type="button" class="onb-next" id="onbNext" aria-label="Siguiente"><span>Siguiente</span><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
  </div>
</div>
<script>
(() => {
  const el = document.getElementById('onb'), track = document.getElementById('onbTrack');
  const dots = [...document.querySelectorAll('#onbDots i')], next = document.getElementById('onbNext');
  let i = 0, alCerrar = null;
  const visto = () => { try { return localStorage.getItem('pd_onb') === '1'; } catch { return true; } };
  const pintar = () => {
    dots.forEach((d, k) => d.classList.toggle('on', k === i));
    const ult = i === dots.length - 1;
    next.classList.toggle('fin', ult);
    next.querySelector('span').textContent = ult ? 'Empezar' : 'Siguiente';
    next.setAttribute('aria-label', ult ? 'Empezar' : 'Siguiente');
    el.dataset.paso = i + 1;
  };
  const ir = k => { i = Math.max(0, Math.min(dots.length - 1, k)); track.scrollTo({left: track.clientWidth * i, behavior: 'smooth'}); pintar(); };
  const cerrar = () => {
    try { localStorage.setItem('pd_onb', '1'); } catch {}
    el.classList.add('sale');
    setTimeout(() => { el.hidden = true; el.classList.remove('sale'); document.documentElement.classList.remove('onb-on'); if (alCerrar) alCerrar(); alCerrar = null; }, 260);
  };
  // Las fotos se piden recién al abrir: si ya se vio la intro, no se descarga nada
  const abrir = fn => { el.querySelectorAll('img[data-src]').forEach(im => { im.src = im.dataset.src; im.removeAttribute('data-src'); }); alCerrar = fn || null; el.hidden = false; document.documentElement.classList.add('onb-on'); track.scrollLeft = 0; i = 0; pintar(); next.focus({preventScroll: true}); };
  track.addEventListener('scroll', () => { const k = Math.round(track.scrollLeft / Math.max(1, track.clientWidth)); if (k !== i) { i = k; pintar(); } }, {passive: true});
  next.onclick = () => i < dots.length - 1 ? ir(i + 1) : cerrar();
  document.getElementById('onbSkip').onclick = cerrar;
  el.addEventListener('keydown', e => { if (e.key === 'ArrowRight') ir(i + 1); if (e.key === 'ArrowLeft') ir(i - 1); if (e.key === 'Escape') cerrar(); });
  window.verIntro = abrir;
  if (!visto()) abrir();
})();
</script>
