/* Light, dark or automatic. Inside Home Assistant "auto" means its
   theme, custom ones included. Runs in <head>, before the first paint.
   The page around this one tells whether that is Home Assistant. */
(function () {
  var root = document.documentElement;
  var want = root.dataset.theme || 'auto';
  var system = window.matchMedia('(prefers-color-scheme: dark)');
  var map = {
    '--tb-bg': '--primary-background-color',
    '--tb-surface': '--card-background-color',
    '--tb-raised': '--secondary-background-color',
    '--tb-text': '--primary-text-color',
    '--tb-muted': '--secondary-text-color',
    '--tb-line': '--divider-color',
    '--tb-accent': '--primary-color',
    '--tb-on-accent': '--text-primary-color',
    '--tb-ok': '--success-color',
    '--tb-warn': '--warning-color',
    '--tb-bad': '--error-color'
  };

  function homeAssistant() {
    if (window.parent === window)
      return null;
    try {
      var el = window.parent.document.documentElement;
      return getComputedStyle(el).getPropertyValue(map['--tb-bg']).trim() ? el : null;
    } catch (e) {
      return null; // another origin, use our own colors
    }
  }

  // The canvas reads every way css can write a color.
  function light(color) {
    if (!color || !CSS.supports('color', color))
      return null;
    var c = document.createElement('canvas').getContext('2d');
    c.canvas.width = c.canvas.height = 1;
    c.fillStyle = color;
    c.fillRect(0, 0, 1, 1);
    var p = c.getImageData(0, 0, 1, 1).data;
    return p[3] < 128 ? null : (p[0] * 299 + p[1] * 587 + p[2] * 114) / 1000 >= 128;
  }

  function isDark(css) {
    var background = light(css.getPropertyValue(map['--tb-bg']).trim());
    if (background !== null)
      return !background;
    return light(css.getPropertyValue(map['--tb-text']).trim()) === true;
  }

  var around = homeAssistant();

  function apply() {
    var ha = want === 'auto' ? around : null;
    var dark = want === 'dark' || (want === 'auto' && system.matches);
    var css = ha && getComputedStyle(ha);
    Object.keys(map).forEach(function (own) {
      var v = css ? css.getPropertyValue(map[own]).trim() : '';
      if (v) root.style.setProperty(own, v);
      else root.style.removeProperty(own);
    });
    if (css) dark = isDark(css);
    root.setAttribute('data-mode', dark ? 'dark' : 'light');
    return ha;
  }

  root.classList.toggle('in-ha', around !== null);
  var ha = apply();
  system.addEventListener('change', apply);
  if (ha) new MutationObserver(apply).observe(ha,
    { attributes: true, attributeFilter: ['style', 'class'] });
})();
