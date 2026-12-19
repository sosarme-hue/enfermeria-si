<?php
// Limpieza SEO de las pedias (19-12-2026). Sirve para cualquier web: el dominio sale de la carpeta.
// Todo pide ?clave=... (la clave no está en el repo; aquí solo su huella).
//
//   ?clave=..                                -> lista las carpetas con páginas
//   ?clave=..&ver=1&sec=p&umbral=900         -> cuenta y dice cuántas fichas irían a noindex (no cambia nada)
//   ?clave=..&hacer=1&sec=p&umbral=900       -> quita los enlaces a las webs hermanas del pie y pone noindex
//                                               en las fichas que no están en guardar-<dominio>.txt y tienen menos de umbral palabras
//   ?clave=..&sitemap=1[&hacer=1]            -> sitemap nuevo solo con las páginas indexables (copia los viejos)
//   ?clave=..&www=1[&hacer=1]                -> redirección 301 de www.<dominio> a <dominio> en .htaccess
//   ?clave=..&deshacer=1&sec=p               -> devuelve esa carpeta como estaba
//   ?clave=..&deshacer_sitemap=1 · &deshacer_www=1
//
// Ficha = página dentro de una subcarpeta (p/, en/p/…) que no se llame index.html.
// Las páginas de la raíz y de las raíces de idioma (en/, ca/…) son portadas y listados: nunca se tocan salvo el pie.
// Las carpetas que empiezan por _ o . y las que son un repositorio git (tienen .git) no se tocan.
header('Content-Type: text/plain; charset=utf-8');
if (hash('sha256', (string)($_GET['clave'] ?? '')) !== '35b9c8872a373053fa8bfea3a90787cb734f8e437e2746fc2cc53f5439086a57') { http_response_code(404); exit; }
@set_time_limit(0);
@ini_set('memory_limit', '1024M');

$raiz  = realpath(__DIR__ . '/..');
$DOM   = basename(dirname($raiz));                 // domains/<dominio>/public_html
$WEB   = "https://$DOM/";
$copia = dirname($raiz) . '/copias-seo-2026-12-19';
$NOI   = '<!--seo-noindex--><meta name="robots" content="noindex, follow"><!--/seo-noindex-->';
$FUERA = ['assets', 'img', 'imagenes', 'images', 'recursos', 'css', 'js', 'fonts', 'cgi-bin'];
$IDIOMAS = ['en', 'ca', 'es', 'fr', 'de', 'it', 'pt', 'eu', 'gl'];
$HERMANAS = '(?!(?:[a-z]+\.)?wikipedia\.org)(?:www\.)?(?:[a-z]+pedia\.(?:com|org|net)|farmacos\.ai|enciclopedias\.si|celebraciones\.org)';
$PROPIA = preg_quote($DOM, '#');

function excluida($rel) {
    global $raiz, $FUERA;
    $acc = '';
    foreach (explode('/', $rel) as $p) {
        if ($p === '' || $p === '.') continue;
        if ($p[0] === '_' || $p[0] === '.' || in_array($p, $FUERA, true)) return true;
        $acc .= "/$p";
        if (file_exists($raiz . $acc . '/.git')) return true;
    }
    return false;
}
function carpetas() {
    global $raiz;
    $out = ['.' => count(glob("$raiz/*.html") ?: [])];
    $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS),
        function ($f) use ($raiz) { return $f->isDir() && !excluida(substr($f->getPathname(), strlen($raiz) + 1)); }),
        RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($raiz) + 1);
        $n = count(glob($f->getPathname() . '/*.html') ?: []);
        if ($n) $out[$rel] = $n;
    }
    ksort($out);
    return $out;
}
function archivos($sec) {
    global $raiz;
    $sec = trim(str_replace('..', '', $sec), '/');
    if ($sec !== '.' && $sec !== '' && excluida($sec)) return [];
    $dir = $sec === '.' || $sec === '' ? $raiz : "$raiz/$sec";
    $l = glob("$dir/*.html") ?: [];
    sort($l);
    return array_map(function ($a) use ($raiz) { return substr($a, strlen($raiz) + 1); }, $l);
}
function es_ficha($a) {
    global $IDIOMAS;
    $d = dirname($a);
    if ($d === '.' || in_array($d, $IDIOMAS, true)) return false;
    return basename($a) !== 'index.html';
}
function palabras($h) {
    foreach (['main', 'article', 'body'] as $t) {
        if (preg_match("#<$t\b[^>]*>(.*?)</$t>#s", $h, $m)) {
            $x = preg_replace('#<(script|style|nav|footer|form)\b[^>]*>.*?</\1>#s', ' ', $m[1]);
            $x = html_entity_decode(strip_tags($x), ENT_QUOTES, 'UTF-8');
            return count(preg_split('/\s+/u', trim($x), -1, PREG_SPLIT_NO_EMPTY));
        }
    }
    return 0;
}
function limpiar_pie($h) {
    global $HERMANAS, $PROPIA;
    $i = strrpos($h, '<footer'); if ($i === false) return [$h, null];
    $k = strpos($h, '</footer>', $i); if ($k === false) return [$h, null];
    $pie = substr($h, $i, $k - $i);
    $n = preg_replace('#<p class="familia">.*?</p>\s*#s', '', $pie);
    $a = '<a\s[^>]*href="https?://' . $HERMANAS . '[^"]*"[^>]*>.*?</a>';
    $n = preg_replace("#\s*(?:·|&middot;|\|)\s*$a#s", '', $n);
    $n = preg_replace("#$a\s*(?:·|&middot;|\|)\s*#s", '', $n);
    $n = preg_replace("#$a#s", '', $n);
    $n = preg_replace('#<(p|div)[^>]*>\s*(?:Webs hermanas|Sister sites|Webs germanes|Red de webs|Network)\s*:?\s*(?:<strong>[^<]*' . $PROPIA . '[^<]*</strong>)?\s*</\1>\s*#iu', '', $n);
    if ($n === $pie) return [$h, null];
    return [substr($h, 0, $i) . $n . substr($h, $k), [$n, $pie]];
}
function pon_noindex($h) {
    global $NOI;
    if (strpos($h, $NOI) !== false || preg_match('#<meta\s+name="robots"#i', $h)) return $h;
    if (preg_match('#<meta\s+charset="[^"]*"\s*/?>#i', $h)) return preg_replace('#(<meta\s+charset="[^"]*"\s*/?>)#i', '$1' . "\n" . $NOI, $h, 1);
    return preg_replace('#(<head[^>]*>)#i', '$1' . "\n" . $NOI, $h, 1);
}

$sec = (string)($_GET['sec'] ?? '');
$umbral = (int)($_GET['umbral'] ?? 900);
$escribir = isset($_GET['hacer']);
$g = __DIR__ . "/guardar-$DOM.txt";
$GUARDAR = is_file($g) ? array_flip(array_filter(array_map('trim', file($g)))) : [];
echo "Web: $DOM · lista de Search Console: " . count($GUARDAR) . " páginas\n\n";

// ---------- www ----------
$WI = '# BEGIN seo-www'; $WF = '# END seo-www';
if (isset($_GET['www']) || isset($_GET['deshacer_www'])) {
    $ht = "$raiz/.htaccess"; $h = is_file($ht) ? file_get_contents($ht) : '';
    $limpio = preg_replace('#' . preg_quote($WI, '#') . '.*?' . preg_quote($WF, '#') . '\n?#s', '', $h);
    if (isset($_GET['deshacer_www'])) { file_put_contents($ht, $limpio, LOCK_EX); echo "Redirección www quitada\n"; exit; }
    $q = str_replace('.', '\\.', $DOM);
    $W = "$WI\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteCond %{HTTP_HOST} ^www\\.$q$ [NC]\nRewriteRule ^(.*)$ https://$DOM/\$1 [R=301,L]\n</IfModule>\n$WF\n";
    $nuevo = $W . $limpio;
    echo $nuevo === $h ? "Ya estaba puesta\n" : "Se pondría al principio de .htaccess:\n\n$W\n";
    if ($escribir && $nuevo !== $h) { @mkdir($copia, 0755, true); if (!is_file("$copia/htaccess") && is_file($ht)) copy($ht, "$copia/htaccess"); file_put_contents($ht, $nuevo, LOCK_EX); echo "Hecho\n"; }
    exit;
}

// ---------- deshacer ----------
if (isset($_GET['deshacer']) && $sec !== '') {
    $f = "$copia/pie-" . str_replace('/', '__', trim($sec, '/')) . '.json';
    $pies = is_file($f) ? json_decode(file_get_contents($f), true) : [];
    $n = 0;
    foreach (archivos($sec) as $a) {
        $h = file_get_contents("$raiz/$a"); $o = $h;
        $h = str_replace("\n" . $NOI, '', $h); $h = str_replace($NOI, '', $h);
        if (isset($pies[$a])) $h = str_replace($pies[$a][0], $pies[$a][1], $h);
        if ($h !== $o) { file_put_contents("$raiz/$a", $h, LOCK_EX); $n++; }
    }
    echo "Devueltos como estaban: $n\n"; exit;
}
if (isset($_GET['deshacer_sitemap'])) {
    $n = 0;
    foreach (glob("$copia/sitemaps/*.xml") ?: [] as $s) { copy($s, "$raiz/" . basename($s)); $n++; }
    @unlink("$raiz/sitemap-seleccion.xml");
    echo "Sitemaps devueltos: $n\n"; exit;
}

// ---------- sitemap ----------
if (isset($_GET['sitemap'])) {
    $urls = []; $fuera = 0;
    foreach (carpetas() as $d => $_) foreach (archivos($d) as $a) {
        $cab = file_get_contents("$raiz/$a", false, null, 0, 8000);
        if (stripos($cab, 'content="noindex') !== false) { $fuera++; continue; }
        if (!preg_match('#<link\s+rel="canonical"\s+href="([^"]+)"#i', $cab, $m)) continue;
        $u = $m[1];
        if (strpos($u, $WEB) !== 0) continue;
        $urls[$u] = date('Y-m-d', filemtime("$raiz/$a"));
    }
    ksort($urls);
    $todos = array_map('basename', glob("$raiz/sitemap*.xml") ?: []);
    $viejos = array_values(array_filter($todos, function ($s) { return $s !== 'sitemap-seleccion.xml' && stripos($s, 'blog') === false; }));
    $blogs = array_values(array_filter($todos, function ($s) { return stripos($s, 'blog') !== false; }));
    echo "URL en el sitemap nuevo: " . count($urls) . "\nPáginas con noindex (fuera): $fuera\nSitemaps viejos que se vaciarían: " . implode(', ', $viejos) . "\nSe mantienen: " . implode(', ', $blogs) . "\n";
    if (!$escribir) { echo "\nSolo revisión. Primeras 10:\n"; foreach (array_slice(array_keys($urls), 0, 10) as $u) echo "  $u\n"; exit; }
    if (count($urls) > 50000) { echo "Más de 50.000 URL: no se escribe\n"; exit; }
    @mkdir("$copia/sitemaps", 0755, true);
    foreach ($viejos as $s) if (!is_file("$copia/sitemaps/$s")) copy("$raiz/$s", "$copia/sitemaps/$s");
    $x = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    foreach ($urls as $u => $f) $x .= "<url><loc>" . htmlspecialchars($u, ENT_XML1) . "</loc><lastmod>$f</lastmod></url>\n";
    file_put_contents("$raiz/sitemap-seleccion.xml", $x . "</urlset>\n", LOCK_EX);
    $vacio = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n</urlset>\n";
    foreach ($viejos as $s) if ($s !== 'sitemap.xml') file_put_contents("$raiz/$s", $vacio, LOCK_EX);
    $idx = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<sitemapindex xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n<sitemap><loc>{$WEB}sitemap-seleccion.xml</loc></sitemap>\n";
    foreach ($blogs as $b) $idx .= "<sitemap><loc>$WEB$b</loc></sitemap>\n";
    file_put_contents("$raiz/sitemap.xml", $idx . "</sitemapindex>\n", LOCK_EX);
    echo "\nHecho: sitemap.xml apunta a sitemap-seleccion.xml" . ($blogs ? ' y ' . implode(', ', $blogs) : '') . "; copias en $copia/sitemaps\n";
    exit;
}

// ---------- listado de carpetas ----------
if ($sec === '') { foreach (carpetas() as $d => $n) printf("%-16s %6d páginas\n", $d, $n); exit; }

// ---------- ver / hacer en una carpeta ----------
$f = "$copia/pie-" . str_replace('/', '__', trim($sec, '/')) . '.json';
$pies = ($escribir && is_file($f)) ? json_decode(file_get_contents($f), true) : [];
$c = ['paginas' => 0, 'fichas' => 0, 'noindex' => 0, 'indexables' => 0, 'pie_limpio' => 0, 'cambiados' => 0];
$ej = []; $ejpie = null;
foreach (archivos($sec) as $a) {
    $h = file_get_contents("$raiz/$a"); $o = $h; $c['paginas']++;
    [$h, $p] = limpiar_pie($h);
    if ($p) { $c['pie_limpio']++; if (!isset($pies[$a])) $pies[$a] = $p; if (!$ejpie) $ejpie = $p; }
    $corta = false;
    if (es_ficha($a)) { $c['fichas']++; $corta = !isset($GUARDAR[$a]) && palabras($o) < $umbral; }
    if ($corta) { $c['noindex']++; if (count($ej) < 5) $ej[] = $a; $h = pon_noindex($h); } else $c['indexables']++;
    if ($escribir && $h !== $o) { file_put_contents("$raiz/$a", $h, LOCK_EX); $c['cambiados']++; }
}
if ($escribir) { @mkdir($copia, 0755, true); file_put_contents($f, json_encode($pies, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
echo "Carpeta: $sec · umbral $umbral\n" . json_encode($c) . "\n";
if ($ej) echo "Ejemplos noindex: " . implode(', ', $ej) . "\n";
if ($ejpie && !$escribir && isset($_GET['pie'])) echo "Pie antes:\n" . $ejpie[1] . "\nPie después:\n" . $ejpie[0] . "\n";
echo $escribir ? "Hecho\n" : "Solo revisión (nada se cambia)\n";
