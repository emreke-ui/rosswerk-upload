<?php
declare(strict_types=1);

/**
 * ROSSWERK Datei-Upload — schlanker Endpunkt ohne Framework.
 * Nimmt Fahrzeugfotos/Dokumente aus dem Framer-Formular entgegen, legt sie ab
 * und liefert einen Abhol-Link zurueck. Der Link wandert als verstecktes
 * Formularfeld in die bestehende Framer-Benachrichtigung — kein SMTP noetig.
 */

// Speicherort liegt NEBEN dem oeffentlichen Verzeichnis, nie darin.
// Aus __DIR__ abgeleitet, damit derselbe Stand auf jeder Domain laeuft.
define('STORE', dirname(__DIR__) . '/storage');
const MAX_FILES  = 10;
const MAX_BYTES  = 15 * 1024 * 1024;   // 15 MB je Datei
const KEEP_DAYS  = 90;
const ORIGINS    = [
    'https://rosswerk.framer.website',
    'https://rosswerk.de',
    'https://www.rosswerk.de',
    'https://miracle-board-876242.framer.app',
];
const ALLOWED = [
    'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
    'image/heic' => 'heic', 'image/heif' => 'heif', 'application/pdf' => 'pdf',
];

function cors(): void {
    $o = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (in_array($o, ORIGINS, true)) {
        header('Access-Control-Allow-Origin: ' . $o);
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 86400');
}

function json(int $code, array $body): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function safeName(string $name): string {
    $name = basename($name);
    $name = preg_replace('/[^A-Za-z0-9._ -]/u', '_', $name) ?? 'datei';
    return mb_substr(trim($name), 0, 80) ?: 'datei';
}

/** Alles aelter als KEEP_DAYS loeschen. Laeuft per Cron und zusaetzlich bei jedem Upload. */
/** Vorschaubild (max. 640 px, JPEG) mit EXIF-Drehung; bei Fehler einfach keins. */
function vorschauBauen(string $quelle, string $ziel): void {
    $img = @imagecreatefromstring((string)file_get_contents($quelle)); if (!$img) return;
    if (function_exists('exif_read_data') && preg_match('/\.jpe?g$/i', $quelle)) {
        $o = (int)(@exif_read_data($quelle)['Orientation'] ?? 1);
        $w = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0; if ($w) { $r = imagerotate($img, $w, 0); if ($r) { imagedestroy($img); $img = $r; } }
    }
    $b = imagesx($img); $hh = imagesy($img); $f = min(1, 640 / max($b, $hh));
    $k = imagescale($img, max(1, (int)round($b * $f)), max(1, (int)round($hh * $f)), IMG_BICUBIC);
    if ($k) { imagejpeg($k, $ziel, 78); imagedestroy($k); }
    imagedestroy($img);
}

function aufraeumen(): void {
    $grenze = time() - KEEP_DAYS * 86400;
    foreach (glob(STORE . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (filemtime($dir) > $grenze) continue;
        foreach (array_merge(glob($dir . '/*') ?: [], glob($dir . '/.thumb-*') ?: []) as $f) @unlink($f);
        @rmdir($dir);
    }
}

$pfad   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
cors();

if ($method === 'OPTIONS') { http_response_code(204); exit; }

/* ---------- Gesundheitscheck ---------- */
if ($pfad === '/health') {
    // Offen fuer jede Herkunft: der Check verraet nichts und muss auch aus
    // Vorschau-/Testumgebungen heraus funktionieren.
    header('Access-Control-Allow-Origin: *');
    json(200, ['ok' => true, 'dienst' => 'rosswerk-upload', 'zeit' => gmdate('c')]);
}

/* ---------- Upload ---------- */
if ($pfad === '/api/upload') {
    if ($method !== 'POST') json(405, ['ok' => false, 'fehler' => 'Nur POST erlaubt.']);

    $o = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($o !== '' && !in_array($o, ORIGINS, true)) {
        json(403, ['ok' => false, 'fehler' => 'Herkunft nicht erlaubt.']);
    }

    // Bestehenden Stapel weiterbefuellen (Nutzer waehlt Fotos in mehreren Schritten).
    $id = (string)($_POST['id'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) $id = bin2hex(random_bytes(16));

    $dir = STORE . '/' . $id;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        json(500, ['ok' => false, 'fehler' => 'Ablage nicht beschreibbar.']);
    }

    $vorhanden = count(glob($dir . '/*') ?: []);
    $eingang   = $_FILES['files'] ?? null;
    if (!$eingang || !is_array($eingang['name'])) {
        json(400, ['ok' => false, 'fehler' => 'Keine Datei empfangen.']);
    }

    $gespeichert = [];
    $fehler      = [];
    $finfo       = new finfo(FILEINFO_MIME_TYPE);

    foreach ($eingang['name'] as $i => $name) {
        if ($vorhanden + count($gespeichert) >= MAX_FILES) {
            $fehler[] = safeName((string)$name) . ': Mehr als ' . MAX_FILES . ' Dateien sind nicht möglich.';
            continue;
        }
        $code = $eingang['error'][$i] ?? UPLOAD_ERR_NO_FILE;
        if ($code !== UPLOAD_ERR_OK) {
            $grund = match ($code) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'größer als 15 MB.',
                UPLOAD_ERR_PARTIAL                        => 'nur teilweise übertragen.',
                UPLOAD_ERR_NO_FILE                        => 'keine Datei.',
                default                                   => 'Uebertragung fehlgeschlagen.',
            };
            $fehler[] = safeName((string)$name) . ': ' . $grund;
            continue;
        }
        $tmp = $eingang['tmp_name'][$i];
        if (!is_uploaded_file($tmp)) { $fehler[] = safeName((string)$name) . ': ungueltig.'; continue; }
        if (filesize($tmp) > MAX_BYTES) {
            $fehler[] = safeName((string)$name) . ': größer als 15 MB.';
            continue;
        }
        $typ = $finfo->file($tmp) ?: '';
        if (!isset(ALLOWED[$typ])) {
            $fehler[] = safeName((string)$name) . ': nur Bilder oder PDF.';
            continue;
        }
        $ziel = sprintf('%s/%02d-%s', $dir, $vorhanden + count($gespeichert) + 1, safeName((string)$name));
        if (!move_uploaded_file($tmp, $ziel)) {
            $fehler[] = safeName((string)$name) . ': konnte nicht abgelegt werden.';
            continue;
        }
        @chmod($ziel, 0640);
        $gespeichert[] = ['name' => basename($ziel), 'bytes' => filesize($ziel), 'typ' => $typ];
    }

    if (!$gespeichert && $fehler) json(422, ['ok' => false, 'fehler' => implode(' ', $fehler)]);

    @touch($dir);
    if (random_int(1, 20) === 1) aufraeumen();

    $basis = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'upload.rosswerk.de');
    json(200, [
        'ok'       => true,
        'id'       => $id,
        'dateien'  => $gespeichert,
        'anzahl'   => $vorhanden + count($gespeichert),
        'link'     => $basis . '/f/' . $id,
        'hinweise' => $fehler,
    ]);
}

/* ---------- Einzelne Datei wieder entfernen ---------- */
if ($pfad === '/api/remove') {
    if ($method !== 'POST') json(405, ['ok' => false, 'fehler' => 'Nur POST erlaubt.']);
    $o = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($o !== '' && !in_array($o, ORIGINS, true)) {
        json(403, ['ok' => false, 'fehler' => 'Herkunft nicht erlaubt.']);
    }
    $id = (string)($_POST['id'] ?? '');
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) json(400, ['ok' => false, 'fehler' => 'Unbekannter Stapel.']);
    $datei = STORE . '/' . $id . '/' . basename((string)($_POST['name'] ?? ''));
    if (is_file($datei)) @unlink($datei);
    @unlink(dirname($datei) . '/.thumb-' . basename($datei) . '.jpg');
    $rest = count(array_filter(glob(STORE . '/' . $id . '/*') ?: [], 'is_file'));
    if ($rest === 0) { foreach (glob(STORE . '/' . $id . '/.thumb-*') ?: [] as $t) @unlink($t); @rmdir(STORE . '/' . $id); }
    json(200, ['ok' => true, 'rest' => $rest]);
}

/* ---------- Abholseite ---------- */
// 31.12.2026: Bilder als Raster auf einen Blick, Antippen öffnet eine Vollbild-Ansicht zum Wischen
// (wie bei WhatsApp). PDFs/HEIC erscheinen als Datei-Kachel. Vorschaubilder werden per GD erzeugt und
// als „.thumb-*“ im Stapel abgelegt (werden mit dem Stapel gelöscht).
function istBild(string $f): bool { return (bool)preg_match('/\.(jpe?g|png|webp)$/i', $f); }

if (preg_match('#^/f/([a-f0-9]{32})/?$#', $pfad, $m)) {
    $dir = STORE . '/' . $m[1];
    if (!is_dir($dir)) { http_response_code(404); echo 'Nicht gefunden oder abgelaufen.'; exit; }
    $dateien = array_values(array_filter(glob($dir . '/*') ?: [], 'is_file'));
    sort($dateien);
    $ablauf = date('d.m.Y', filemtime($dir) + KEEP_DAYS * 86400);
    $basis = '/f/' . $m[1] . '/';
    $bilder = []; $andere = [];
    foreach ($dateien as $f) {
        $e = ['n' => basename($f), 'u' => $basis . rawurlencode(basename($f)), 'mb' => (filesize($f) < 102400 ? max(1, (int)round(filesize($f) / 1024)) . ' KB' : round(filesize($f) / 1048576, 2) . ' MB')];
        if (istBild($f)) $bilder[] = $e; else $andere[] = $e;
    }
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    $h = fn(string $t) => htmlspecialchars($t, ENT_QUOTES);
    echo '<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">';
    echo '<meta name="robots" content="noindex,nofollow"><title>ROSSWERK — Kundenupload</title>';
    echo '<style>
*{box-sizing:border-box}body{background:#000;color:#fff;font:15px/1.6 system-ui,-apple-system,sans-serif;margin:0;padding:28px 20px 40px}
.wrap{max-width:1100px;margin:0 auto}h1{font-size:20px;letter-spacing:.08em;text-transform:uppercase;margin:0 0 4px}
.kopf{display:flex;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;gap:12px;margin:0 0 20px}
p{color:#B6BCC9;margin:0}a{color:#F2BD91}
.btn{display:inline-flex;align-items:center;gap:8px;border:1px solid rgba(242,189,145,.5);color:#F2BD91;text-decoration:none;border-radius:999px;padding:8px 16px;font-size:14px;background:none;cursor:pointer}
.raster{display:grid;grid-template-columns:repeat(2,1fr);gap:8px}
@media(min-width:640px){.raster{grid-template-columns:repeat(3,1fr);gap:10px}}@media(min-width:960px){.raster{grid-template-columns:repeat(4,1fr)}}
.kachel{position:relative;aspect-ratio:1;border-radius:14px;overflow:hidden;background:#111;border:1px solid rgba(255,255,255,.1);padding:0;cursor:zoom-in;display:block;width:100%}
.kachel img{width:100%;height:100%;object-fit:cover;display:block;transition:transform .3s}.kachel:hover img{transform:scale(1.03)}
.nr{position:absolute;left:8px;bottom:8px;background:rgba(0,0,0,.6);color:#fff;font-size:12px;border-radius:999px;padding:1px 8px}
ul{list-style:none;padding:0;margin:20px 0 0;max-width:640px}li{border:1px solid rgba(255,255,255,.12);border-radius:16px;padding:14px 18px;margin:0 0 10px;display:flex;justify-content:space-between;gap:16px}
small{color:#B6BCC9}
#lb{position:fixed;inset:0;background:#000;z-index:10;display:none;flex-direction:column}#lb.auf{display:flex}
#lb .leiste{display:flex;align-items:center;justify-content:space-between;padding:calc(10px + env(safe-area-inset-top)) 14px 10px;gap:10px}
#lb .zahl{font-size:14px;color:#B6BCC9;min-width:60px}#lb .rechts{display:flex;gap:8px}
#lb .ic{width:42px;height:42px;border-radius:50%;border:1px solid rgba(255,255,255,.2);background:rgba(255,255,255,.06);color:#fff;font-size:20px;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;cursor:pointer}
#spur{flex:1;display:flex;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:none;overscroll-behavior:contain}#spur::-webkit-scrollbar{display:none}
#spur figure{flex:0 0 100%;scroll-snap-align:center;scroll-snap-stop:always;margin:0;display:flex;align-items:center;justify-content:center;padding:0 0 calc(10px + env(safe-area-inset-bottom))}
#spur img{max-width:100%;max-height:100%;object-fit:contain;user-select:none;-webkit-user-drag:none}
#lb .pf{position:absolute;top:50%;transform:translateY(-50%);display:none}@media(hover:hover){#lb .pf{display:inline-flex}}#lb .l{left:14px}#lb .r{right:14px}
</style>';
    echo '<div class="wrap"><div class="kopf"><div><h1>Kundenupload</h1><p>' . count($dateien) . ' Datei(en) &middot; verfügbar bis ' . $ablauf . '</p></div>';
    if (count($dateien) > 1 && class_exists('ZipArchive')) echo '<a class="btn" href="' . $basis . 'alle.zip">&#8595; Alle herunterladen</a>';
    echo '</div>';
    if ($bilder) {
        echo '<div class="raster">';
        foreach ($bilder as $i => $b) echo '<button class="kachel" data-i="' . $i . '" aria-label="Bild ' . ($i + 1) . ' öffnen"><img src="' . $h($b['u']) . '?vorschau=1" alt="' . $h($b['n']) . '" loading="lazy" decoding="async"><span class="nr">' . ($i + 1) . '</span></button>';
        echo '</div>';
    }
    if ($andere) {
        echo '<ul>';
        foreach ($andere as $a) echo '<li><a href="' . $h($a['u']) . '" target="_blank" rel="noopener">' . $h($a['n']) . '</a><small>' . $a['mb'] . '</small></li>';
        echo '</ul>';
    }
    echo '</div>';
    if ($bilder) {
        echo '<div id="lb" role="dialog" aria-modal="true" aria-label="Bildansicht"><div class="leiste"><span class="zahl" id="zahl"></span><div class="rechts">';
        echo '<a class="ic" id="dl" href="#" download title="Bild herunterladen" aria-label="Bild herunterladen">&#8595;</a><button class="ic" id="zu" title="Schließen" aria-label="Schließen">&#10005;</button></div></div>';
        echo '<div id="spur">';
        foreach ($bilder as $b) echo '<figure><img data-src="' . $h($b['u']) . '" alt="' . $h($b['n']) . '"></figure>';
        echo '</div><button class="ic pf l" id="zurueck" aria-label="Vorheriges Bild">&#8249;</button><button class="ic pf r" id="weiter" aria-label="Nächstes Bild">&#8250;</button></div>';
        echo '<script>(function(){var lb=document.getElementById("lb"),sp=document.getElementById("spur"),figs=sp.children,n=figs.length,akt=0,zahl=document.getElementById("zahl"),dl=document.getElementById("dl");
function lade(i){[i-1,i,i+1].forEach(function(k){if(k<0||k>=n)return;var im=figs[k].firstChild;if(!im.src)im.src=im.getAttribute("data-src");});}
function zeig(i){akt=Math.max(0,Math.min(n-1,i));zahl.textContent=(akt+1)+" / "+n;dl.href=figs[akt].firstChild.getAttribute("data-src");lade(akt);}
function geh(i,sanft){i=(i+n)%n;sp.scrollTo({left:i*sp.clientWidth,behavior:sanft?"smooth":"auto"});zeig(i);}
function auf(i){lb.classList.add("auf");document.body.style.overflow="hidden";geh(i,false);history.pushState({lb:1},"");}
function zu(){if(!lb.classList.contains("auf"))return;lb.classList.remove("auf");document.body.style.overflow="";}
document.querySelectorAll(".kachel").forEach(function(k){k.addEventListener("click",function(){auf(+k.getAttribute("data-i"));});});
var t;sp.addEventListener("scroll",function(){clearTimeout(t);t=setTimeout(function(){if(!lb.classList.contains("auf")||!sp.clientWidth)return;zeig(Math.round(sp.scrollLeft/sp.clientWidth));},60);},{passive:true});
document.getElementById("zu").onclick=function(){history.back();};
document.getElementById("weiter").onclick=function(){geh(akt+1,true);};document.getElementById("zurueck").onclick=function(){geh(akt-1,true);};
window.addEventListener("popstate",zu);window.addEventListener("resize",function(){if(lb.classList.contains("auf"))geh(akt,false);});
document.addEventListener("keydown",function(e){if(!lb.classList.contains("auf"))return;if(e.key==="ArrowRight")geh(akt+1,true);else if(e.key==="ArrowLeft")geh(akt-1,true);else if(e.key==="Escape")history.back();});
})();</script>';
    }
    exit;
}

/* ---------- Alle Dateien als ZIP ---------- */
if (preg_match('#^/f/([a-f0-9]{32})/alle\.zip$#', $pfad, $m)) {
    $dir = STORE . '/' . $m[1];
    $dateien = array_values(array_filter(glob($dir . '/*') ?: [], 'is_file'));
    if (!$dateien || !class_exists('ZipArchive')) { http_response_code(404); echo 'Nicht gefunden.'; exit; }
    $tmp = tempnam(sys_get_temp_dir(), 'rwzip');
    $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE);
    foreach ($dateien as $f) $z->addFile($f, basename($f));
    $z->close();
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($tmp));
    header('Content-Disposition: attachment; filename="ROSSWERK-Kundenupload-' . date('Y-m-d', filemtime($dir)) . '.zip"');
    header('X-Robots-Tag: noindex, nofollow');
    readfile($tmp); @unlink($tmp);
    exit;
}

/* ---------- Einzelne Datei ausliefern ---------- */
if (preg_match('#^/f/([a-f0-9]{32})/(.+)$#', $pfad, $m)) {
    $datei = STORE . '/' . $m[1] . '/' . basename(rawurldecode($m[2]));
    if (!is_file($datei)) { http_response_code(404); echo 'Nicht gefunden.'; exit; }
    if (isset($_GET['vorschau']) && istBild($datei) && function_exists('imagecreatefromstring')) {
        $t = dirname($datei) . '/.thumb-' . basename($datei) . '.jpg';
        if (!is_file($t) || filemtime($t) < filemtime($datei)) vorschauBauen($datei, $t);
        if (is_file($t)) { header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($t)); header('Cache-Control: private, max-age=86400'); header('X-Robots-Tag: noindex, nofollow'); readfile($t); exit; }
    }
    header('Cache-Control: private, max-age=86400');
    header('Content-Type: ' . ((new finfo(FILEINFO_MIME_TYPE))->file($datei) ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($datei));
    header('Content-Disposition: inline; filename="' . basename($datei) . '"');
    header('X-Robots-Tag: noindex, nofollow');
    readfile($datei);
    exit;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "ROSSWERK Upload-Dienst.\n";
