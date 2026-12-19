<?php
// Limpieza SEO de Medicapedia (19-12-2026).
// Todo pide ?clave=... (la clave no está en el repo; aquí solo su huella).
//
//   ?clave=..                         -> lista las carpetas con fichas y cuántas hay
//   ?clave=..&ver=1&sec=p             -> cuenta palabras de las fichas de esa carpeta (no cambia nada)
//   ?clave=..&ver=1&sec=p&umbral=400  -> además dice cuántas quedarían en noindex
//   ?clave=..&hacer=1&sec=p&umbral=400 -> quita la línea «Webs hermanas» y pone noindex en las fichas cortas
//   ?clave=..&sitemap=1               -> enseña cuántas URL irían al sitemap nuevo (no cambia nada)
//   ?clave=..&sitemap=1&hacer=1       -> copia los sitemaps viejos y escribe el sitemap nuevo
//   &lista=1 (con ver o hacer)        -> la ficha solo queda indexable si está en guardar.txt (páginas que Google
//                                        ya ha enseñado alguna vez, según Search Console) o si tiene umbral palabras o más
//   ?clave=..&www=1[&hacer=1]         -> redirección 301 de www.medicapedia.org a medicapedia.org en .htaccess
//   ?clave=..&deshacer=1&sec=p        -> devuelve esa carpeta tal como estaba
//   ?clave=..&deshacer_sitemap=1      -> devuelve los sitemaps viejos
//
// sec es la carpeta relativa a public_html: «.» (páginas sueltas de la raíz), «p», «en», «en/p», «ca/enf»…
header('Content-Type: text/plain; charset=utf-8');
if (hash('sha256', (string)($_GET['clave'] ?? '')) !== '35b9c8872a373053fa8bfea3a90787cb734f8e437e2746fc2cc53f5439086a57') { http_response_code(404); exit; }
@set_time_limit(0);
@ini_set('memory_limit', '512M');

$raiz  = realpath(__DIR__ . '/..');
$copia = dirname($raiz) . '/copias-seo-medicapedia-2026-12-19';
$WEB   = 'https://medicapedia.org/';
$NOI   = '<!--seo-noindex--><meta name="robots" content="noindex, follow"><!--/seo-noindex-->';
$FAM   = '#<p class="familia">.*?</p>\s*#s';
$FUERA = ['assets', 'img', 'recursos'];
$VIEJOS = ['sitemap.xml', 'sitemap-auto-1.xml', 'sitemap-es.xml', 'sitemap-en.xml', 'sitemap-ca.xml', 'sitemap-nuevas.xml'];

function carpetas() {
    global $raiz, $FUERA;
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS),
        function ($f) use ($FUERA) {
            $n = $f->getFilename();
            if ($f->isDir()) return $n[0] !== '_' && $n[0] !== '.' && !in_array($n, $FUERA, true);
            return substr($n, -5) === '.html';
        }), RecursiveIteratorIterator::LEAVES_ONLY);
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($raiz) + 1);
        $d = dirname($rel);
        $out[$d][] = $rel;
    }
    ksort($out);
    return $out;
}
function archivos($sec) {
    global $raiz;
    $sec = trim(str_replace('..', '', $sec), '/');
    $dir = $sec === '.' || $sec === '' ? $raiz : "$raiz/$sec";
    $l = glob("$dir/*.html") ?: [];
    sort($l);
    return array_map(function ($a) use ($raiz) { return substr($a, strlen($raiz) + 1); }, $l);
}
function palabras($h) {
    $i = strpos($h, '<div class="texto">');
    if ($i === false) return -1;               // no es una ficha (portada, listado…)
    $k = strpos($h, '</article>', $i);
    $t = substr($h, $i, $k === false ? null : $k - $i);
    $t = html_entity_decode(strip_tags(preg_replace('#<(script|style)[^>]*>.*?</\1>#s', ' ', $t)), ENT_QUOTES, 'UTF-8');
    return count(preg_split('/\s+/u', trim($t), -1, PREG_SPLIT_NO_EMPTY));
}
function tramo($n) {
    foreach ([150, 250, 400, 600, 900] as $t) if ($n < $t) return "<$t";
    return '900+';
}
$sec = (string)($_GET['sec'] ?? '');
$GUARDAR = isset($_GET['lista']) ? array_flip(array_filter(array_map('trim', file(__DIR__ . '/guardar.txt')))) : null;
$WWW_INI = '# BEGIN seo-www'; $WWW_FIN = '# END seo-www';
$WWW = "$WWW_INI\n<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteCond %{HTTP_HOST} ^www\\.medicapedia\\.org$ [NC]\nRewriteRule ^(.*)$ https://medicapedia.org/$1 [R=301,L]\n</IfModule>\n$WWW_FIN\n";
if (isset($_GET['www']) || isset($_GET['deshacer_www'])) {
    $ht = "$raiz/.htaccess"; $h = is_file($ht) ? file_get_contents($ht) : '';
    $limpio = preg_replace('#' . preg_quote($WWW_INI, '#') . '.*?' . preg_quote($WWW_FIN, '#') . '\n?#s', '', $h);
    if (isset($_GET['deshacer_www'])) { file_put_contents($ht, $limpio, LOCK_EX); echo "Redirección www quitada\n"; exit; }
    $nuevo = $WWW . $limpio;
    echo $nuevo === $h ? "Ya estaba puesta\n" : "Se pondría al principio de .htaccess:\n\n$WWW\n";
    if (isset($_GET['hacer']) && $nuevo !== $h) { @mkdir($copia, 0755, true); if (!is_file("$copia/htaccess")) copy($ht, "$copia/htaccess"); file_put_contents($ht, $nuevo, LOCK_EX); echo "Hecho\n"; }
    exit;
}
$umbral = (int)($_GET['umbral'] ?? 0);
$escribir = isset($_GET['hacer']);
echo "Raíz: $raiz\n\n";

// ---------- deshacer ----------
if (isset($_GET['deshacer']) && $sec !== '') {
    $f = "$copia/familia-" . str_replace('/', '__', trim($sec, '/')) . '.json';
    $fam = is_file($f) ? json_decode(file_get_contents($f), true) : [];
    $n = 0;
    foreach (archivos($sec) as $a) {
        $h = file_get_contents("$raiz/$a"); $o = $h;
        $h = str_replace($NOI, '', $h);
        if (isset($fam[$a]) && strpos($h, '<p class="familia">') === false) $h = str_replace('</footer>', $fam[$a] . '</footer>', $h);
        if ($h !== $o) { file_put_contents("$raiz/$a", $h, LOCK_EX); $n++; }
    }
    echo "Devueltos como estaban: $n\n"; exit;
}
if (isset($_GET['deshacer_sitemap'])) {
    $n = 0;
    foreach ($VIEJOS as $s) if (is_file("$copia/sitemaps/$s")) { copy("$copia/sitemaps/$s", "$raiz/$s"); $n++; }
    @unlink("$raiz/sitemap-seleccion.xml");
    echo "Sitemaps devueltos: $n\n"; exit;
}

// ---------- sitemap ----------
if (isset($_GET['sitemap'])) {
    $urls = []; $fuera = 0;
    foreach (carpetas() as $d => $lista) foreach ($lista as $a) {
        $cab = file_get_contents("$raiz/$a", false, null, 0, 6000);
        if (strpos($cab, 'name="robots" content="noindex') !== false) { $fuera++; continue; }
        if (!preg_match('#<link rel="canonical" href="([^"]+)"#', $cab, $m)) continue;
        if (strpos($m[1], $WEB) !== 0) continue;
        $urls[$m[1]] = date('Y-m-d', filemtime("$raiz/$a"));
    }
    ksort($urls);
    echo "URL en el sitemap nuevo: " . count($urls) . "\nFichas con noindex (fuera): $fuera\n";
    if (!$escribir) { echo "\nSolo revisión (nada se cambia). Primeras 15:\n"; foreach (array_slice(array_keys($urls), 0, 15) as $u) echo "  $u\n"; exit; }
    @mkdir("$copia/sitemaps", 0755, true);
    foreach ($VIEJOS as $s) if (is_file("$raiz/$s") && !is_file("$copia/sitemaps/$s")) copy("$raiz/$s", "$copia/sitemaps/$s");
    $x = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    foreach ($urls as $u => $f) $x .= "<url><loc>" . htmlspecialchars($u, ENT_XML1) . "</loc><lastmod>$f</lastmod></url>\n";
    file_put_contents("$raiz/sitemap-seleccion.xml", $x . "</urlset>\n", LOCK_EX);
    $idx = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<sitemapindex xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n<sitemap><loc>{$WEB}sitemap-seleccion.xml</loc></sitemap>\n";
    if (is_file("$raiz/sitemap-blog.xml")) $idx .= "<sitemap><loc>{$WEB}sitemap-blog.xml</loc></sitemap>\n";
    file_put_contents("$raiz/sitemap.xml", $idx . "</sitemapindex>\n", LOCK_EX);
    $vacio = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n</urlset>\n";
    foreach (array_slice($VIEJOS, 1) as $s) if (is_file("$raiz/$s")) file_put_contents("$raiz/$s", $vacio, LOCK_EX);
    echo "\nHecho: sitemap.xml apunta a sitemap-seleccion.xml; los viejos quedan vacíos (copias en $copia/sitemaps)\n";
    exit;
}

// ---------- listado de carpetas ----------
if ($sec === '') {
    foreach (carpetas() as $d => $l) printf("%-12s %6d páginas\n", $d, count($l));
    exit;
}

// ---------- ver / hacer en una carpeta ----------
$tr = []; $quedan = 0; $noidx = 0; $listados = 0; $cambia = 0; $fam = [];
$f = "$copia/familia-" . str_replace('/', '__', trim($sec, '/')) . '.json';
if ($escribir && is_file($f)) $fam = json_decode(file_get_contents($f), true);
$ejemplos = [];
foreach (archivos($sec) as $a) {
    $h = file_get_contents("$raiz/$a"); $o = $h;
    $n = palabras($h);
    if ($n < 0) $listados++; else { $tr[tramo($n)] = ($tr[tramo($n)] ?? 0) + 1; }
    $corta = $n >= 0 && $umbral > 0 && $n < $umbral && ($GUARDAR === null || !isset($GUARDAR[$a]));
    if ($corta) { $noidx++; if (count($ejemplos) < 8) $ejemplos[] = "$a ($n palabras)"; } else $quedan++;
    if (!$escribir) continue;
    if (preg_match($FAM, $h, $m)) { if (!isset($fam[$a])) $fam[$a] = $m[0]; $h = preg_replace($FAM, '', $h, 1); }
    if ($corta && strpos($h, $NOI) === false) {
        if (preg_match('#<meta name="robots"[^>]*>#', $h)) { echo "$a: ya tiene meta robots, no se toca\n"; }
        else $h = preg_replace('#(<meta charset="[^"]*">)#i', '$1' . "\n" . $NOI, $h, 1);
    }
    if ($h !== $o) { file_put_contents("$raiz/$a", $h, LOCK_EX); $cambia++; }
}
if ($escribir) { @mkdir($copia, 0755, true); file_put_contents($f, json_encode($fam, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
ksort($tr, SORT_NATURAL);
echo "Carpeta: $sec\nPáginas: " . ($listados + array_sum($tr)) . " (fichas " . array_sum($tr) . ", listados $listados)\n";
echo "Palabras por ficha: " . json_encode($tr) . "\n";
if ($umbral) echo "Con umbral $umbral: noindex $noidx · se quedan indexables $quedan\n";
if ($ejemplos) echo "Ejemplos noindex:\n  " . implode("\n  ", $ejemplos) . "\n";
echo "\n" . ($escribir ? "Hecho: $cambia archivos cambiados" : "Solo revisión (nada se cambia)") . "\n";
