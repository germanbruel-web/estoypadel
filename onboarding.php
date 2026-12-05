<?php
declare(strict_types=1);
// ============================================================
//  onboarding.php — Bienvenida de 3 pantallas (primera visita)
//  Se incluye en index.php y elegir-ciudad.php. Se muestra una sola vez por navegador
//  (localStorage "pd_onb"); "¿Cómo funciona?" la vuelve a abrir con window.verIntro().
//  Fotos: img/onb-1..3.webp (recortes livianos 600×800 de la foto del hero, en blanco y negro;
//  el color lo pone el gradiente de cada pantalla).
// ============================================================
$topo = '<svg class="onb-topo" viewBox="0 0 400 300" preserveAspectRatio="xMidYMid slice" aria-hidden="true"><g fill="none" stroke="currentColor" stroke-width="1.4">'
      . '<path d="M-20 60c60-30 120 20 180-5s110-60 260-10"/><path d="M-20 95c70-25 115 25 185 0s120-55 255-8"/>'
      . '<path d="M-20 130c60-20 130 30 190 5s120-50 250-5"/><path d="M-20 170c80-30 120 30 200 4s110-40 240 0"/>'
      . '<path d="M-20 210c70-20 140 25 200 0s120-35 240 6"/><path d="M-20 250c60-15 130 22 205-2s110-30 235 8"/>'
      . '<path d="M250 40c30 10 50 40 30 70s-70 20-75-10 15-68 45-60z"/><path d="M255 58c18 6 30 26 17 44s-44 12-47-6 10-42 30-38z"/></g></svg>';
?>
<div class="onb" id="onb" role="dialog" aria-modal="true" aria-label="Bienvenida a ESTOY padel" hidden>
  <button type="button" class="onb-skip" id="onbSkip">Saltar</button>
  <div class="onb-track" id="onbTrack">
    <section class="onb-s s1" aria-roledescription="pantalla" aria-label="1 de 3">
      <div class="onb-art"><img class="onb-foto" data-src="img/onb-1.webp" alt="" width="600" height="800" decoding="async"><?= $topo ?>
        <div class="onb-ico"><svg viewBox="0 0 64 64" aria-hidden="true"><rect x="12" y="8" width="40" height="48" rx="6" fill="none" stroke="currentColor" stroke-width="3.2"/><path d="M12 32h40M32 8v48" stroke="currentColor" stroke-width="2.2" stroke-dasharray="3 3"/><circle cx="43" cy="20" r="5.5" fill="currentColor"/></svg></div>
      </div>
      <div class="onb-txt">
        <span class="onb-k"><?= marcaHtml() ?></span>
        <h2>Armá tu partido en minutos</h2>
        <p>Juntamos a los que quieren jugar <b>hoy o mañana</b> con los clubes a los que les falta gente.</p>
      </div>
    </section>
    <section class="onb-s s2" aria-roledescription="pantalla" aria-label="2 de 3">
      <div class="onb-art"><img class="onb-foto" data-src="img/onb-2.webp" alt="" width="600" height="800" decoding="async"><?= $topo ?>
        <div class="onb-ico"><svg viewBox="0 0 64 64" aria-hidden="true"><circle cx="26" cy="22" r="9" fill="currentColor"/><path d="M8 54c1.5-11 8.5-17 18-17s16.5 6 18 17z" fill="currentColor"/><path d="M42 10h14a4 4 0 0 1 4 4v9a4 4 0 0 1-4 4h-8l-6 5v-5a4 4 0 0 1-4-4v-9a4 4 0 0 1 4-4z" fill="none" stroke="currentColor" stroke-width="3"/></svg></div>
      </div>
      <div class="onb-txt">
        <span class="onb-k">Para jugadores</span>
        <h2>Decí que estás</h2>
        <p>Publicá tu horario y tu nivel, solo o en pareja. Te escriben por WhatsApp y <b>tu número no queda a la vista</b>.</p>
      </div>
    </section>
    <section class="onb-s s3" aria-roledescription="pantalla" aria-label="3 de 3">
      <div class="onb-art"><img class="onb-foto" data-src="img/onb-3.webp" alt="" width="600" height="800" decoding="async"><?= $topo ?>
        <div class="onb-ico"><svg viewBox="0 0 64 64" aria-hidden="true"><path d="M32 6l20 7v15c0 14-8.6 24-20 30C20.6 52 12 42 12 28V13z" fill="none" stroke="currentColor" stroke-width="3.2" stroke-linejoin="round"/><path d="M24 31h16M32 23v16" stroke="currentColor" stroke-width="4" stroke-linecap="round"/></svg></div>
      </div>
      <div class="onb-txt">
        <span class="onb-k">Para clubes</span>
        <h2>¿Te falta gente?</h2>
        <p>Publicá el partido o el americanito con tu usuario de club, compartí el link y elegí a quién sumar. <b>Solo vos ves quién se anotó.</b></p>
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
