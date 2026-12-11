<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

header('Cache-Control: no-store, private');
header('Pragma: no-cache');

$pdo = ame_db();
$schools = $pdo->query("SELECT s.code, s.name, s.category, s.postal_address, s.phone, s.email, r.name AS region_name
    FROM schools s
    LEFT JOIN regions r ON r.id = s.region_id
    WHERE s.status = 'active'
    ORDER BY s.name")->fetchAll();
$adminExists = (bool) $pdo->query("SELECT 1
    FROM user_assignments ua
    JOIN roles r ON r.id = ua.role_id AND r.code = 'SYSTEM_ADMIN'
    JOIN users u ON u.id = ua.user_id AND u.status = 'active'
    WHERE ua.is_active = 1
      AND (ua.active_from IS NULL OR ua.active_from <= CURDATE())
      AND (ua.active_to IS NULL OR ua.active_to >= CURDATE())
    LIMIT 1")->fetchColumn();
$schoolCount = count($schools);
$schoolRegions = [];
$primarySchoolCount = 0;
$highSchoolCount = 0;
$impactYear = (int) date('Y');
$learnerCount = 0;
$activeTeachingStaffCount = 0;
try {
    $learnerStmt = $pdo->prepare("SELECT COUNT(DISTINCT e.student_id)
        FROM enrolments e
        JOIN academic_years ay ON ay.id = e.academic_year_id AND ay.school_id = e.school_id
        JOIN students st ON st.id = e.student_id AND st.school_id = e.school_id
        JOIN schools s ON s.id = e.school_id
        WHERE ay.name = :year
          AND e.enrolment_status = 'enrolled'
          AND st.status = 'active'
          AND s.status = 'active'");
    $learnerStmt->execute(['year' => (string) $impactYear]);
    $learnerCount = (int) $learnerStmt->fetchColumn();

    $staffStmt = $pdo->prepare("SELECT COUNT(DISTINCT sm.id)
        FROM staff_members sm
        JOIN schools s ON s.id = sm.school_id
        WHERE sm.staff_category = 'teaching'
          AND sm.status = 'active'
          AND s.status = 'active'");
    $staffStmt->execute();
    $activeTeachingStaffCount = (int) $staffStmt->fetchColumn();
} catch (Throwable $exception) {
    error_log('Homepage impact counts could not be loaded: ' . $exception->getMessage());
}
foreach ($schools as $school) {
    $regionName = trim((string) ($school['region_name'] ?? ''));
    if ($regionName !== '') {
        $schoolRegions[$regionName] = true;
    }

    $category = mb_strtolower(trim((string) ($school['category'] ?? '')), 'UTF-8');
    if (strpos($category, 'primary') !== false) {
        $primarySchoolCount++;
    } elseif (strpos($category, 'high') !== false) {
        $highSchoolCount++;
    }
}
$schoolRegionNames = array_keys($schoolRegions);
sort($schoolRegionNames, SORT_NATURAL | SORT_FLAG_CASE);

function ame_home_escape(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="index,follow">
    <meta name="theme-color" content="#0a2540">
    <title>AME Schools Board | Schools and family access</title>
    <link rel="stylesheet" href="<?php echo ame_home_escape(ame_app_url('assets/app.css?v=' . (string) filemtime(__DIR__ . '/assets/app.css'))); ?>">
    <style>
        :root { color-scheme: light; --navy:#0a2540; --green:#0b6847; --green-dark:#084d36; --gold:#d8aa3b; --ink:#142d43; --muted:#607286; --line:#dce5ec; }
        * { box-sizing:border-box; }
        html { scroll-behavior:smooth; scroll-padding-top:88px; }
        body { margin:0; background:#f6f8fa; color:var(--ink); font-family:Inter,"DM Sans",Arial,sans-serif; }
        a { color:inherit; }
        .public-header { position:sticky; top:0; z-index:20; border-bottom:1px solid #ffffff24; background:rgba(8,31,53,.96); color:#fff; backdrop-filter:blur(14px); }
        .public-nav { display:flex; width:min(1180px,calc(100% - 40px)); min-height:88px; align-items:center; justify-content:space-between; gap:24px; margin:auto; }
        .public-brand { display:inline-flex; min-width:0; align-items:center; gap:12px; text-decoration:none; }
        .public-brand .public-brand-marks { display:flex; flex:none; align-items:center; gap:5px; }
        .public-brand-marks img:first-child { width:64px; height:64px; padding:4px; border:1px solid var(--gold); border-radius:12px; background:#fff; object-fit:contain; }
        .public-brand-marks img:last-child { width:64px; height:64px; object-fit:contain; }
        .public-brand span { display:grid; gap:3px; }
        .public-brand strong { font-size:17px; letter-spacing:.03em; }
        .public-brand small { color:#b8c8d6; font-size:11px; letter-spacing:.08em; text-transform:uppercase; }
        .public-nav-links { display:flex; align-items:center; gap:24px; }
        .public-nav-links a { color:#d5e0e8; font-size:13px; font-weight:650; text-decoration:none; }
        .public-nav-links a:hover { color:#fff; }
        .public-button { display:inline-flex; min-height:44px; align-items:center; justify-content:center; gap:8px; padding:0 18px; border:1px solid transparent; border-radius:8px; background:var(--green); color:#fff !important; font-size:13px; font-weight:800; text-decoration:none; transition:background .18s ease,transform .18s ease; }
        .public-button:hover { transform:translateY(-1px); background:var(--green-dark); }
        .public-button.light { border-color:#ffffff58; background:#ffffff12; }
        .public-button.light:hover { background:#ffffff22; }
        .public-hero { position:relative; overflow:hidden; background:radial-gradient(ellipse at 82% 28%,#13745062,transparent 35%),linear-gradient(120deg,#0a2540 0%,#0b3047 56%,#104c42 100%); color:#fff; }
        .public-hero::before,.public-hero::after { position:absolute; width:440px; height:440px; border:1px solid #ffffff13; border-radius:50%; content:""; pointer-events:none; }
        .public-hero::before { top:-240px; right:6%; }
        .public-hero::after { right:-150px; bottom:-330px; width:620px; height:620px; border-color:#f6c95d27; }
        .public-hero-inner { position:relative; z-index:1; display:grid; width:min(1180px,calc(100% - 40px)); min-height:510px; grid-template-columns:minmax(0,1.15fr) minmax(390px,.85fr); align-items:center; gap:35px; margin:auto; padding:70px 0 82px; }
        .public-eyebrow { display:flex; align-items:center; gap:9px; margin:0 0 18px; color:#99e3bf; font-size:11px; font-weight:850; letter-spacing:.17em; text-transform:uppercase; }
        .public-eyebrow::before { width:25px; height:2px; background:var(--gold); content:""; }
        .public-hero h1 { max-width:760px; margin:0; font-family:Manrope,Inter,Arial,sans-serif; font-size:clamp(38px,6vw,68px); font-weight:800; letter-spacing:-.045em; line-height:1.04; }
        .public-hero h1 span { color:#f1ce79; }
        .public-hero-copy { max-width:625px; margin:22px 0 0; color:#d3dfe7; font-size:16px; line-height:1.75; }
        .public-hero-actions { display:flex; flex-wrap:wrap; gap:11px; margin-top:28px; }
        .public-network-art { position:relative; display:grid; min-height:410px; place-items:center; isolation:isolate; }
        .public-network-art::before,.public-network-art::after { position:absolute; z-index:-1; border:1px solid #ffffff26; border-radius:50%; content:""; }
        .public-network-art::before { width:282px; height:282px; box-shadow:0 0 0 36px #ffffff08,0 0 0 74px #ffffff05; }
        .public-network-art::after { width:365px; height:190px; border-style:dashed; border-color:#f1ce7952; transform:rotate(-28deg); }
        .network-art-label { position:absolute; top:-9px; left:50%; display:flex; align-items:center; gap:8px; padding:8px 11px; border:1px solid #ffffff2b; border-radius:999px; background:#0b3047; color:#d5e6dc; font-size:9px; font-weight:850; letter-spacing:.12em; transform:translateX(-50%); }
        .network-art-label::before { width:7px; height:7px; border-radius:50%; background:#f1ce79; box-shadow:0 0 12px #f1ce79; content:""; }
        .network-core { position:relative; z-index:2; display:flex; width:150px; height:200px; flex-direction:column; align-items:center; justify-content:center; gap:3px; overflow:hidden; border:1px solid #ffffff85; border-radius:75px 75px 25px 25px; background:linear-gradient(160deg,#fff,#edf4ec); box-shadow:0 22px 50px #04182760,0 0 0 8px #ffffff10; color:var(--navy); }
        .network-core-logos { display:flex; height:82px; align-items:center; justify-content:center; gap:7px; }
        .network-core-logos img { flex:none; object-fit:contain; }
        .network-core-logos img:first-child { width:64px; height:76px; }
        .network-core-logos img:last-child { width:64px; height:76px; }
        .network-core strong { font-family:Georgia,serif; font-size:12px; letter-spacing:.02em; }
        .network-core span { color:var(--green); font-size:8px; font-weight:800; letter-spacing:.1em; text-transform:uppercase; }
        .network-school { position:absolute; z-index:3; top:50%; left:50%; display:flex; width:178px; min-height:56px; align-items:center; gap:9px; padding:8px 11px; border:1px solid #ffffffbd; border-radius:13px; background:#fffffff2; box-shadow:0 12px 30px #04182735; color:var(--navy); font-size:10px; font-weight:800; line-height:1.3; --orbit-radius:165px; animation:network-orbit 48s linear infinite; }
        .network-school img { flex:0 0 35px; width:35px; height:35px; object-fit:contain; }
        .network-school-initial { display:grid; flex:0 0 35px; width:35px; height:35px; place-items:center; border-radius:9px; background:#e9f4ed; color:var(--green); font-size:14px; }
        .network-school-1 { --start-angle:-135deg; }
        .network-school-2 { --start-angle:-45deg; }
        .network-school-3 { --start-angle:135deg; }
        .network-school-4 { --start-angle:45deg; }
        @keyframes network-orbit {
            from { transform:translate(-50%,-50%) rotate(var(--start-angle)) translateX(var(--orbit-radius)) rotate(calc(0deg - var(--start-angle))); }
            to { transform:translate(-50%,-50%) rotate(calc(var(--start-angle) + 360deg)) translateX(var(--orbit-radius)) rotate(calc(0deg - var(--start-angle) - 360deg)); }
        }
        .school-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:15px; }
        .school-discovery { display:grid; grid-template-columns:minmax(220px,1fr) auto; align-items:center; gap:16px; margin:0 0 23px; padding:15px; border:1px solid #dfe7df; border-radius:14px; background:#fff; box-shadow:0 10px 30px #0a254008; }
        .school-search-wrap { position:relative; }
        .school-search-wrap::before { position:absolute; top:50%; left:14px; color:#758798; content:"⌕"; font-size:23px; line-height:1; transform:translateY(-56%); }
        .school-search { width:100%; min-height:45px; padding:0 14px 0 42px; border:1px solid #dce5ec; border-radius:9px; background:#f9fbfa; color:var(--ink); font:inherit; font-size:12px; outline:none; }
        .school-search:focus { border-color:var(--green); box-shadow:0 0 0 3px #0b68471c; }
        .school-filters { display:flex; flex-wrap:wrap; justify-content:flex-end; gap:7px; }
        .school-filter { min-height:36px; padding:0 12px; border:1px solid #dfe8e2; border-radius:999px; background:#fff; color:#536b5e; cursor:pointer; font:inherit; font-size:10px; font-weight:800; transition:background .16s ease,color .16s ease,border-color .16s ease; }
        .school-filter:hover,.school-filter[aria-pressed="true"] { border-color:var(--green); background:var(--green); color:#fff; }
        .school-region-filter { min-height:36px; max-width:180px; padding:0 28px 0 12px; border:1px solid #dfe8e2; border-radius:999px; background:#f7faf8; color:#405568; font:inherit; font-size:10px; font-weight:750; }
        .school-region-filter:focus-visible { outline:3px solid #0b684733; outline-offset:2px; }
        .school-results { margin:0 0 11px; color:var(--muted); font-size:11px; }
        .school-card[hidden] { display:none; }
        .school-no-results { display:none; padding:28px; border:1px dashed #b9c9bf; border-radius:12px; background:#fff; color:var(--muted); font-size:13px; text-align:center; }
        .school-no-results.is-visible { display:block; }
        .public-highlights { display:grid; width:min(1180px,calc(100% - 40px)); grid-template-columns:repeat(4,1fr); margin:-30px auto 0; position:relative; z-index:2; border:1px solid var(--line); border-radius:13px; background:#fff; box-shadow:0 14px 36px #0a254012; }
        .public-highlight { padding:21px 25px; }
        .public-highlight + .public-highlight { border-left:1px solid #e8edf1; }
        .public-highlight strong { display:block; color:var(--navy); font-size:19px; }
        .public-highlight span { display:block; margin-top:5px; color:var(--muted); font-size:11px; }
        .homepage-notices-spotlight { display:grid; grid-template-columns:minmax(0,1.25fr) minmax(280px,.75fr); gap:18px; }
        .school-spotlight,.announcements-panel { border:1px solid var(--line); border-radius:14px; background:#fff; box-shadow:0 8px 24px #0a254008; }
        .school-spotlight { display:grid; grid-template-columns:minmax(220px,.75fr) minmax(0,1.25fr); overflow:hidden; }
        .school-spotlight-mark { display:grid; min-height:300px; place-items:center; background:linear-gradient(145deg,#edf7f0,#f8faf7); }
        .school-spotlight-mark img { width:min(170px,72%); max-height:220px; object-fit:contain; }
        .school-spotlight-copy { padding:28px; }
        .school-spotlight-copy h3 { margin:8px 0 10px; color:var(--navy); font-size:24px; }
        .school-spotlight-copy p { margin:0; color:var(--muted); font-size:13px; line-height:1.75; }
        .spotlight-link { display:inline-flex; margin-top:18px; color:var(--green-dark); font-size:12px; font-weight:850; text-decoration:none; }
        .announcements-panel { padding:22px; }
        .announcements-panel h3 { margin:0 0 15px; color:var(--navy); font-size:16px; }
        .announcement-item { display:grid; grid-template-columns:42px minmax(0,1fr); gap:11px; padding:13px 0; border-top:1px solid #edf1f3; }
        .announcement-item:first-of-type { border-top:0; padding-top:0; }
        .announcement-date { display:grid; height:42px; place-items:center; border-radius:9px; background:#edf7f0; color:var(--green-dark); font-size:10px; font-weight:900; line-height:1.1; text-align:center; }
        .announcement-item strong { display:block; color:var(--navy); font-size:12px; line-height:1.35; }
        .announcement-item p { margin:4px 0 0; color:var(--muted); font-size:11px; line-height:1.55; }
        .public-section { width:min(1180px,calc(100% - 40px)); margin:0 auto; padding:78px 0; }
        .public-section-heading { display:flex; align-items:flex-end; justify-content:space-between; gap:24px; margin-bottom:25px; }
        .public-section-heading .public-eyebrow { margin-bottom:10px; color:var(--green); }
        .public-section h2 { margin:0; color:var(--navy); font-family:Manrope,Inter,Arial,sans-serif; font-size:clamp(28px,4vw,40px); letter-spacing:-.035em; line-height:1.15; }
        .public-section-heading > p { max-width:420px; margin:0; color:var(--muted); font-size:13px; line-height:1.7; }
        .calendar-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:15px; }
        .calendar-term { padding:22px; border:1px solid var(--line); border-top:3px solid var(--green); border-radius:12px; background:#fff; box-shadow:0 4px 14px #0a254008; }
        .calendar-term h3 { margin:0 0 18px; color:var(--navy); font-size:16px; }
        .calendar-dates { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:12px; }
        .calendar-dates div { display:grid; gap:5px; }
        .calendar-dates span { color:var(--muted); font-size:10px; font-weight:750; letter-spacing:.08em; text-transform:uppercase; }
        .calendar-dates time { color:var(--navy); font-size:14px; font-weight:800; }
        .calendar-break { margin-top:17px; padding:11px 12px; border-radius:8px; background:#fff8e6; color:#745815; font-size:11px; line-height:1.55; }
        .calendar-break strong { display:block; }
        .calendar-source { margin:18px 0 0; color:var(--muted); font-size:11px; line-height:1.6; }
        .school-card { position:relative; display:flex; min-height:218px; flex-direction:column; overflow:hidden; padding:22px; border:1px solid var(--line); border-top:3px solid var(--green); border-radius:12px; background:linear-gradient(145deg,#fff 0%,#fff 72%,#f4f8f4 100%); box-shadow:0 4px 14px #0a254008; transition:transform .18s ease,box-shadow .18s ease; }
        .school-card:hover { transform:translateY(-3px); box-shadow:0 12px 26px #0a254014; }
        .school-card-top { display:flex; align-items:center; gap:14px; }
        .school-card h3 { margin:0; color:var(--navy); font-size:17px; line-height:1.35; }
        .school-identity-mark { display:grid; flex:0 0 54px; width:54px; height:54px; place-items:center; overflow:hidden; border:1px solid #e5e9d8; border-radius:15px; background:#f7f8ee; color:var(--green); font-size:19px; font-weight:900; }
        .school-identity-mark img { width:100%; height:100%; padding:5px; object-fit:contain; }
        .school-meta { display:flex; flex-wrap:wrap; gap:6px; margin-top:13px; }
        .school-meta span { padding:5px 8px; border:1px solid #e0ebe5; border-radius:999px; background:#f5faf7; color:#416451; font-size:10px; font-weight:700; }
        .school-contact { display:grid; gap:5px; margin-top:14px; color:var(--muted); font-size:11px; overflow-wrap:anywhere; }
        .school-contact a { color:var(--green-dark); text-decoration:none; }
        .school-card .school-login { margin-top:auto; padding-top:18px; color:var(--green-dark); font-size:12px; font-weight:800; text-decoration:none; }
        .school-card .school-login:hover { text-decoration:underline; }
        .public-empty { padding:28px; border:1px dashed #cbd7df; border-radius:12px; background:#fff; color:var(--muted); font-size:13px; }
        .about-history-leadership { display:grid; grid-template-columns:minmax(0,1fr) minmax(300px,.72fr); gap:40px; align-items:start; }
        .about-history-copy > p:not(.public-eyebrow) { max-width:760px; margin:16px 0 0; color:var(--muted); font-size:14px; line-height:1.8; }
        .district-leader { display:flex; align-items:center; gap:18px; padding:16px; border:1px solid var(--line); border-radius:14px; background:#fff; box-shadow:0 8px 24px #0a254008; }
        .district-leader img { flex:0 0 124px; width:124px; height:154px; border-radius:9px; object-fit:cover; object-position:center 22%; }
        .district-leader-label { margin:0 0 9px; color:var(--green); font-size:10px; font-weight:850; letter-spacing:.09em; text-transform:uppercase; }
        .district-leader h3 { margin:0; color:var(--navy); font-size:16px; line-height:1.35; }
        .district-leader-role { margin:7px 0 0; color:var(--green-dark); font-size:12px; font-weight:750; line-height:1.5; }
        .district-leader-region { margin:9px 0 0; color:var(--muted); font-size:11px; line-height:1.6; }
        .about-content-block { margin-top:42px; }
        .about-content-heading { display:flex; align-items:flex-end; justify-content:space-between; gap:24px; margin-bottom:20px; }
        .about-content-heading .public-eyebrow { margin-bottom:8px; color:var(--green); }
        .about-content-heading h3 { margin:0; color:var(--navy); font-family:Manrope,Inter,Arial,sans-serif; font-size:clamp(22px,3vw,30px); letter-spacing:-.025em; }
        .about-content-heading > p { max-width:560px; margin:0; color:var(--muted); font-size:13px; line-height:1.7; }
        .about-principles-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:13px; }
        .about-principle { display:grid; grid-template-columns:32px minmax(0,1fr); align-items:start; gap:12px; padding:17px; border:1px solid var(--line); border-radius:11px; background:#fff; }
        .about-principle-number { display:grid; width:32px; height:32px; place-items:center; border-radius:9px; background:#edf7f0; color:var(--green); font-size:12px; font-weight:900; }
        .about-principle h4 { margin:1px 0 0; color:var(--navy); font-size:12px; }
        .about-principle p { margin:6px 0 0; color:var(--muted); font-size:11px; line-height:1.6; }
        .about-direction-note { margin:0 0 14px; color:var(--muted); font-size:11px; line-height:1.6; }
        .about-direction { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:15px; margin-top:32px; }
        .about-direction article { padding:22px; border:1px solid var(--line); border-radius:12px; background:#fff; }
        .about-direction h3 { margin:0; color:var(--navy); font-size:15px; }
        .about-direction p { margin:9px 0 0; color:var(--muted); font-size:13px; line-height:1.7; }
        .family-callout { display:grid; grid-template-columns:minmax(0,1fr) auto; align-items:center; gap:28px; padding:34px; border:1px solid #184966; border-radius:16px; background:linear-gradient(115deg,#0a2540,#104239); color:#fff; }
        .family-callout h2 { color:#fff; }
        .family-callout p { max-width:650px; margin:12px 0 0; color:#d0dde4; font-size:13px; line-height:1.7; }
        .public-footer { margin-top:20px; background:#071d32; color:#c6d3dd; }
        .public-footer-inner { display:flex; width:min(1180px,calc(100% - 40px)); align-items:center; justify-content:space-between; gap:24px; margin:auto; padding:24px 0; font-size:11px; }
        .public-footer-brand { display:flex; align-items:center; gap:10px; }
        .public-footer-marks { display:flex; align-items:center; gap:5px; }
        .public-footer-marks img:first-child { width:35px; height:38px; object-fit:contain; }
        .public-footer-marks img:last-child { width:35px; height:38px; object-fit:contain; }
        .public-footer-brand strong { color:#fff; }
        .public-footer a { color:#d7e8df; text-decoration:none; }
        .public-footer a:hover { text-decoration:underline; }
        @media (max-width:1230px) and (min-width:901px) {
            .public-hero-inner { grid-template-columns:minmax(0,1.05fr) minmax(508px,.95fr); gap:16px; }
        }
        @media (max-width:900px) {
            .public-nav-links { gap:15px; }
            .public-hero-inner { grid-template-columns:1fr; gap:10px; }
            .public-network-art { width:min(100%,620px); min-height:410px; margin:0 auto; transform:none; }
            .school-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
            .about-history-leadership { grid-template-columns:1fr; gap:25px; }
            .district-leader { max-width:560px; }
            .about-principles-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
            .about-content-heading { align-items:flex-start; flex-direction:column; gap:10px; }
        }
        @media (max-width:680px) {
            html { scroll-padding-top:110px; }
            .public-nav { width:calc(100% - 28px); min-height:68px; gap:10px; }
            .public-brand { gap:8px; }
            .public-brand-marks { gap:3px; }
            .public-brand-marks img:first-child { width:48px; height:50px; padding:3px; border-radius:10px; }
            .public-brand-marks img:last-child { width:48px; height:50px; }
            .public-brand strong { font-size:14px; }
            .public-brand small { font-size:9px; }
            .public-nav-links a:not(.public-button) { display:none; }
            .public-button { min-height:40px; padding:0 13px; font-size:11px; }
            .public-hero-inner { width:calc(100% - 36px); min-height:0; grid-template-columns:1fr; gap:28px; padding:58px 0 62px; }
            .public-hero h1 { font-size:clamp(40px,11vw,57px); }
            .public-hero-copy { font-size:14px; }
            .public-network-art { display:none; }
            .public-highlights { width:calc(100% - 28px); grid-template-columns:1fr; margin-top:-20px; }
            .public-highlight { padding:14px 17px; }
            .public-highlight + .public-highlight { border-top:1px solid #e8edf1; border-left:0; }
            .public-highlight strong { font-size:16px; }
            .homepage-notices-spotlight { grid-template-columns:1fr; }
            .school-spotlight { grid-template-columns:1fr; }
            .school-spotlight-mark { min-height:220px; }
            .public-section { width:calc(100% - 32px); padding:58px 0; }
            .public-section-heading { align-items:flex-start; flex-direction:column; gap:12px; }
            .calendar-grid { grid-template-columns:1fr; }
            .school-discovery { grid-template-columns:1fr; }
            .school-filters { justify-content:flex-start; }
            .school-grid { grid-template-columns:1fr; }
            .school-card { min-height:195px; }
            .about-principles-grid { grid-template-columns:1fr; }
            .about-direction { grid-template-columns:1fr; margin-top:25px; }
            .family-callout { grid-template-columns:1fr; padding:24px 20px; }
            .public-footer-inner { width:calc(100% - 32px); align-items:flex-start; flex-direction:column; gap:10px; padding:20px 0; }
        }
        @media (prefers-reduced-motion:reduce) {
            html { scroll-behavior:auto; }
            .public-button,.school-filter,.school-card { transition:none; }
            .school-card:hover { transform:none; }
            .network-school { animation:none; transform:translate(-50%,-50%) rotate(var(--start-angle)) translateX(var(--orbit-radius)) rotate(calc(0deg - var(--start-angle))); }
        }
    </style>
</head>
<body>
<header class="public-header">
    <nav class="public-nav" aria-label="Main navigation">
        <a class="public-brand" href="#top" aria-label="AME Schools Board homepage">
            <span class="public-brand-marks" aria-hidden="true">
                <img src="<?php echo ame_home_escape(ame_app_url('assets/brand/ame-schools-board.png')); ?>" alt="">
                <img src="<?php echo ame_home_escape(ame_app_url('assets/brand/ame-methodist-episcopal.svg')); ?>" alt="">
            </span>
            <span><strong>AME Schools Board</strong><small>18th Episcopal District · Eswatini</small></span>
        </a>
        <div class="public-nav-links">
            <a href="#schools">Our schools</a>
            <a href="#calendar">School calendar</a>
            <a href="#about">About AME-SMS</a>
            <a class="public-button" href="<?php echo ame_home_escape(ame_app_url('login.php')); ?>">Portal sign in <span aria-hidden="true">→</span></a>
        </div>
    </nav>
</header>
<main id="top">
    <section class="public-hero">
        <div class="public-hero-inner">
            <div>
                <p class="public-eyebrow">AME 18th Episcopal District · Eswatini</p>
                <h1>Many schools.<br><span>One shared promise.</span></h1>
                <p class="public-hero-copy">Every community has a story worth celebrating. Discover the AME schools shaping young minds across Eswatini, then connect with your school through one secure place for families and staff.</p>
                <div class="public-hero-actions">
                    <a class="public-button" href="#schools">Find your school <span aria-hidden="true">↓</span></a>
                    <a class="public-button light" href="<?php echo ame_home_escape(ame_app_url('login.php')); ?>">Sign in to your portal</a>
                </div>
            </div>
            <div class="public-network-art" aria-label="A connected network of AME schools">
                <div class="network-art-label"><?php echo number_format($schoolCount); ?> schools · One community</div>
                <div class="network-core">
                    <div class="network-core-logos">
                        <img src="<?php echo ame_home_escape(ame_app_url('assets/brand/ame-methodist-episcopal.svg')); ?>" alt="African Methodist Episcopal Church emblem">
                        <img src="<?php echo ame_home_escape(ame_app_url('assets/brand/ame-schools-board.png')); ?>" alt="AME Schools Board logo">
                    </div>
                    <strong>Growing together</strong>
                    <span>AME · Eswatini</span>
                </div>
                <?php foreach (array_slice($schools, 0, 4) as $networkIndex => $networkSchool): ?>
                    <?php $networkEmblem = ame_school_emblem_asset((string) $networkSchool['code']); ?>
                    <div class="network-school network-school-<?php echo (int) ($networkIndex + 1); ?>">
                        <?php if ($networkEmblem !== null): ?>
                            <img src="<?php echo ame_home_escape(ame_app_url($networkEmblem)); ?>" alt="" aria-hidden="true">
                        <?php else: ?>
                            <span class="network-school-initial" aria-hidden="true"><?php echo ame_home_escape(mb_strtoupper(mb_substr((string) $networkSchool['name'], 0, 1, 'UTF-8'), 'UTF-8')); ?></span>
                        <?php endif; ?>
                        <span><?php echo ame_home_escape($networkSchool['name']); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <div class="public-highlights" aria-label="School network overview">
        <div class="public-highlight"><strong><?php echo number_format($schoolCount); ?> active <?php echo $schoolCount === 1 ? 'school' : 'schools'; ?></strong><span>Find a school in the AME network</span></div>
        <div class="public-highlight"><strong><?php echo number_format($learnerCount); ?> learners</strong><span>Active enrolments · <?php echo (int) $impactYear ?></span></div>
        <div class="public-highlight"><strong><?php echo number_format($activeTeachingStaffCount); ?> teachers</strong><span>Active teaching staff · AME network</span></div>
        <div class="public-highlight"><strong><?php echo number_format(count($schoolRegionNames)); ?> regions</strong><span>Connected communities across Eswatini</span></div>
    </div>

    <section class="public-section" aria-label="School spotlight and announcements">
        <div class="public-section-heading">
            <div><p class="public-eyebrow">From across the network</p><h2>Stories and announcements</h2></div>
            <p>School highlights, Board updates, and key dates for the AME community.</p>
        </div>
        <div class="homepage-notices-spotlight">
            <?php $spotlightSchool = $schools[0] ?? null; ?>
            <div>
                <?php if ($spotlightSchool): ?>
                    <?php $spotlightEmblem = ame_school_emblem_asset((string) $spotlightSchool['code']); ?>
                    <article class="school-spotlight">
                        <div class="school-spotlight-mark">
                            <?php if ($spotlightEmblem !== null): ?>
                                <img src="<?php echo ame_home_escape(ame_app_url($spotlightEmblem)); ?>" alt="<?php echo ame_home_escape($spotlightSchool['name']); ?> emblem" loading="lazy">
                            <?php else: ?>
                                <span aria-hidden="true"><?php echo ame_home_escape(mb_strtoupper(mb_substr((string) $spotlightSchool['name'], 0, 1, 'UTF-8'), 'UTF-8')); ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="school-spotlight-copy">
                            <p class="public-eyebrow">School spotlight</p>
                            <h3><?php echo ame_home_escape($spotlightSchool['name']); ?></h3>
                            <p><?php echo ame_home_escape($spotlightSchool['region_name'] ?? 'Eswatini'); ?> <?php echo ame_home_escape(trim((string) ($spotlightSchool['category'] ?? 'school'))); ?> serving the AME community through learning, character and Christian values.</p>
                            <a class="spotlight-link" href="#schools">View schools directory <span aria-hidden="true">→</span></a>
                        </div>
                    </article>
                <?php endif; ?>
            </div>
            <aside class="announcements-panel" aria-label="Latest announcements">
                <h3>Latest announcements</h3>
                <article class="announcement-item">
                    <time class="announcement-date" datetime="2027-01-26"><span>JAN</span>26</time>
                    <div><strong>2027 first term opens</strong><p>Schools resume for the first term on 26 January 2027.</p></div>
                </article>
                <article class="announcement-item">
                    <time class="announcement-date" datetime="2027-06-21"><span>JUN</span>21</time>
                    <div><strong>Second-term mid-term break</strong><p>Mid-term break is published for 21–25 June 2027.</p></div>
                </article>
                <article class="announcement-item">
                    <time class="announcement-date" datetime="2026-10-01"><span>BOARD</span>26</time>
                    <div><strong>2027 school calendar published</strong><p>Term opening and closing dates are available in the calendar section.</p></div>
                </article>
            </aside>
        </div>
    </section>

    <section id="schools" class="public-section">
        <div class="public-section-heading">
            <div><p class="public-eyebrow"><?php echo number_format($schoolCount); ?> places to grow</p><h2>Meet our schools</h2></div>
            <p>From primary classrooms to high school ambitions, each school brings its own spirit to our shared AME community.</p>
        </div>
        <?php if ($schools): ?>
            <div class="school-discovery">
                <label class="school-search-wrap">
                    <span class="sr-only">Search schools by name or region</span>
                    <input class="school-search" id="school-search" type="search" placeholder="Search schools, regions..." autocomplete="off">
                </label>
                <div class="school-filters" role="group" aria-label="Filter schools by level">
                    <button class="school-filter" type="button" data-school-filter="all" aria-pressed="true">All schools</button>
                    <button class="school-filter" type="button" data-school-filter="primary" aria-pressed="false">Primary</button>
                    <button class="school-filter" type="button" data-school-filter="high" aria-pressed="false">High school</button>
                    <label class="sr-only" for="school-region-filter">Filter schools by region</label>
                    <select class="school-region-filter" id="school-region-filter">
                        <option value="all">All regions</option>
                        <?php foreach ($schoolRegionNames as $regionName): ?>
                            <option value="<?php echo ame_home_escape($regionName); ?>"><?php echo ame_home_escape($regionName); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <p class="school-results" id="school-results" role="status" aria-live="polite"></p>
            <div class="school-grid">
                <?php foreach ($schools as $school): ?>
                    <?php
                    $phoneLink = preg_replace('/[^0-9+]/', '', (string) ($school['phone'] ?? ''));
                    $schoolEmblem = ame_school_emblem_asset((string) $school['code']);
                    $schoolSearchText = trim((string) $school['name'] . ' ' . (string) ($school['category'] ?? '') . ' ' . (string) ($school['region_name'] ?? ''));
                    ?>
                    <article class="school-card" data-school-search="<?php echo ame_home_escape($schoolSearchText); ?>" data-school-category="<?php echo ame_home_escape($school['category'] ?? ''); ?>" data-school-region="<?php echo ame_home_escape($school['region_name'] ?? ''); ?>">
                        <div class="school-card-top">
                            <span class="school-identity-mark">
                                <?php if ($schoolEmblem !== null): ?>
                                    <img src="<?php echo ame_home_escape(ame_app_url($schoolEmblem)); ?>" alt="<?php echo ame_home_escape($school['name']); ?> emblem" loading="lazy">
                                <?php else: ?>
                                    <span aria-hidden="true"><?php echo ame_home_escape(mb_strtoupper(mb_substr((string) $school['name'], 0, 1, 'UTF-8'), 'UTF-8')); ?></span>
                                <?php endif; ?>
                            </span>
                            <h3><?php echo ame_home_escape($school['name']); ?></h3>
                        </div>
                        <div class="school-meta">
                            <?php if (trim((string) ($school['category'] ?? '')) !== ''): ?><span><?php echo ame_home_escape($school['category']); ?></span><?php endif; ?>
                            <?php if (trim((string) ($school['region_name'] ?? '')) !== ''): ?><span><?php echo ame_home_escape($school['region_name']); ?></span><?php endif; ?>
                        </div>
                        <div class="school-contact">
                            <?php if (trim((string) ($school['postal_address'] ?? '')) !== ''): ?><span><?php echo ame_home_escape($school['postal_address']); ?></span><?php endif; ?>
                            <?php if ($phoneLink !== ''): ?><a href="tel:<?php echo ame_home_escape($phoneLink); ?>"><?php echo ame_home_escape($school['phone']); ?></a><?php endif; ?>
                            <?php if (trim((string) ($school['email'] ?? '')) !== ''): ?><a href="mailto:<?php echo ame_home_escape($school['email']); ?>"><?php echo ame_home_escape($school['email']); ?></a><?php endif; ?>
                        </div>
                        <a class="school-login" href="<?php echo ame_home_escape(ame_app_url('login.php')); ?>">Go to portal sign in <span aria-hidden="true">→</span></a>
                    </article>
                <?php endforeach; ?>
            </div>
            <p class="school-no-results" id="school-no-results">No schools match that search. Try another name, region, or school level.</p>
        <?php else: ?>
            <p class="public-empty">The school directory is being prepared. Please use portal sign in if your school has already provided an account.</p>
        <?php endif; ?>
    </section>

    <section id="calendar" class="public-section">
        <div class="public-section-heading">
            <div>
                <p class="public-eyebrow">Published calendar · Eswatini</p>
                <h2>2027 Academic Year</h2>
            </div>
            <p>Official term opening and closing dates, including the published mid-term break.</p>
        </div>
        <div class="calendar-grid">
            <article class="calendar-term">
                <h3>First Term</h3>
                <div class="calendar-dates">
                    <div><span>Opens</span><time datetime="2027-01-26">26 January</time></div>
                    <div><span>Closes</span><time datetime="2027-04-09">9 April</time></div>
                </div>
            </article>
            <article class="calendar-term">
                <h3>Second Term</h3>
                <div class="calendar-dates">
                    <div><span>Opens</span><time datetime="2027-05-04">4 May</time></div>
                    <div><span>Closes</span><time datetime="2027-08-06">6 August</time></div>
                </div>
                <div class="calendar-break">
                    <strong>Mid-term break</strong>
                    <time datetime="2027-06-21">21 June</time> – <time datetime="2027-06-25">25 June 2027</time>
                </div>
            </article>
            <article class="calendar-term">
                <h3>Third Term</h3>
                <div class="calendar-dates">
                    <div><span>Opens</span><time datetime="2027-09-08">8 September</time></div>
                    <div><span>Closes</span><time datetime="2027-12-03">3 December</time></div>
                </div>
            </article>
        </div>
        <p class="calendar-source">Source: Eswatini Ministry of Education and Training, 2027 Official School Calendar announcement (October 2026).</p>
    </section>

    <section id="about" class="public-section" style="padding-top:8px">
        <div class="about-history-leadership">
            <div class="about-history-copy">
                <p class="public-eyebrow">Our History and Background</p>
                <h2>Building a legacy through education</h2>
                <p>The African Methodist Episcopal (AME) Church has a longstanding Christian heritage and a commitment to spiritual development, education and community empowerment.</p>
                <p>In Eswatini, AME-affiliated schools form part of this educational heritage, contributing to the development of young people through teaching, learning, discipline and Christian values.</p>
                <p>The AME Schools Board – Eswatini serves the educational interests of the AME school network, with a commitment to strengthening educational standards, promoting effective school administration and supporting the growth and development of affiliated schools.</p>
                <p>Working together with school leadership, educators, parents and communities, the Board seeks to build an educational environment that nurtures academic excellence, good character and responsible future leaders.</p>
            </div>
            <aside class="district-leader" aria-labelledby="district-leader-name">
                <img src="<?php echo ame_home_escape(ame_app_url('assets/brand/bishop-jeffrey-cooper.png')); ?>" alt="Bishop Jeffrey B. Cooper Sr." loading="lazy">
                <div>
                    <p class="district-leader-label">AME Church district leadership</p>
                    <h3 id="district-leader-name">Bishop Jeffrey B. Cooper Sr.</h3>
                    <p class="district-leader-role">Presiding Bishop · 18th Episcopal District</p>
                    <p class="district-leader-region">The district includes Eswatini, Botswana, Lesotho and Mozambique.</p>
                </div>
            </aside>
        </div>
        <div class="about-content-block">
            <div class="about-content-heading">
                <div>
                    <p class="public-eyebrow">Our Educational Commitment</p>
                    <h3>Education that develops the whole learner</h3>
                </div>
                <p>The AME Schools Board – Eswatini is committed to promoting an educational environment where every learner can develop academically, socially, morally and spiritually.</p>
            </div>
            <div class="about-principles-grid">
                <article class="about-principle"><span class="about-principle-number" aria-hidden="true">01</span><div><h4>Academic Excellence</h4><p>Promoting quality teaching, effective learning and improved academic performance across AME schools.</p></div></article>
                <article class="about-principle"><span class="about-principle-number" aria-hidden="true">02</span><div><h4>Christian Values</h4><p>Encouraging faith, discipline, honesty, respect, integrity and compassion in the school community.</p></div></article>
                <article class="about-principle"><span class="about-principle-number" aria-hidden="true">03</span><div><h4>Effective School Governance</h4><p>Supporting responsible leadership, accountability and sound administration within affiliated schools.</p></div></article>
                <article class="about-principle"><span class="about-principle-number" aria-hidden="true">04</span><div><h4>Learner Development</h4><p>Nurturing learners' intellectual, social, emotional and moral development while preparing them for future responsibilities.</p></div></article>
                <article class="about-principle"><span class="about-principle-number" aria-hidden="true">05</span><div><h4>Teacher Development</h4><p>Encouraging professional growth, continuous learning and the development of educators.</p></div></article>
                <article class="about-principle"><span class="about-principle-number" aria-hidden="true">06</span><div><h4>Community Partnership</h4><p>Strengthening collaboration between schools, parents, churches and communities to improve educational outcomes.</p></div></article>
                <article class="about-principle"><span class="about-principle-number" aria-hidden="true">07</span><div><h4>Continuous Improvement</h4><p>Promoting innovation, effective use of technology and sustainable development throughout the AME school network.</p></div></article>
            </div>
        </div>
        <div class="about-content-block">
            <div class="about-content-heading">
                <div><p class="public-eyebrow">Our direction</p><h3>Vision and Mission</h3></div>
            </div>
            <p class="about-direction-note">These are proposed website statements and are not represented as official Board resolutions.</p>
        <div class="about-direction">
            <article>
                <h3>Our Vision</h3>
                <p>To be a leading Christian educational network that nurtures academically excellent, morally upright and socially responsible learners who become productive members of society.</p>
            </article>
            <article>
                <h3>Our Mission</h3>
                <p>To provide leadership, guidance and support to AME-affiliated schools through quality education, Christian values, effective governance and continuous school development.</p>
            </article>
        </div>
        </div>
    </section>

    <section id="families" class="public-section" style="padding-top:0">
        <div class="family-callout">
            <div>
                <p class="public-eyebrow">Parents, learners &amp; staff</p>
                <h2>Already have an account?</h2>
                <p>Sign in with the account details provided by your school. If you need access or cannot see a linked learner, contact the school office.</p>
                <?php if (!$adminExists): ?><p style="margin-top:14px;color:#cbd5e1;font-size:12px">Setting up AME-SMS for the first time? <a href="<?php echo ame_home_escape(ame_app_url('setup.php')); ?>" style="color:#b5edca;font-weight:800">Create the first administrator account</a>.</p><?php endif; ?>
            </div>
            <a class="public-button" href="<?php echo ame_home_escape(ame_app_url('login.php')); ?>">Open portal sign in <span aria-hidden="true">→</span></a>
        </div>
    </section>
</main>
<footer class="public-footer">
    <div class="public-footer-inner">
        <div class="public-footer-brand">
            <span class="public-footer-marks" aria-hidden="true">
                <img src="<?php echo ame_home_escape(ame_app_url('assets/brand/ame-schools-board.png')); ?>" alt="">
                <img src="<?php echo ame_home_escape(ame_app_url('assets/brand/ame-methodist-episcopal.svg')); ?>" alt="">
            </span>
            <span><strong>AME Schools Board</strong><br>18th Episcopal District · Eswatini</span>
        </div>
        <span>AME-SMS · School community and family access</span>
        <a href="<?php echo ame_home_escape(ame_app_url('login.php')); ?>">Portal sign in</a>
    </div>
</footer>
<script>
    const schoolCards = Array.from(document.querySelectorAll('.school-card'));
    const schoolSearch = document.getElementById('school-search');
    const schoolRegionFilter = document.getElementById('school-region-filter');
    const schoolResults = document.getElementById('school-results');
    const schoolNoResults = document.getElementById('school-no-results');
    const schoolFilterButtons = Array.from(document.querySelectorAll('[data-school-filter]'));
    if (schoolSearch && schoolRegionFilter && schoolResults && schoolNoResults) {
        let activeSchoolLevel = 'all';
        let activeSchoolRegion = 'all';

        function updateSchoolDirectory() {
            const searchTerm = schoolSearch.value.trim().toLocaleLowerCase();
            let visibleCount = 0;

            schoolCards.forEach((card) => {
                const category = card.dataset.schoolCategory.toLocaleLowerCase();
                const region = card.dataset.schoolRegion.toLocaleLowerCase();
                const matchesLevel = activeSchoolLevel === 'all'
                    || (activeSchoolLevel === 'primary' && category.includes('primary'))
                    || (activeSchoolLevel === 'high' && category.includes('high'));
                const matchesRegion = activeSchoolRegion === 'all' || region === activeSchoolRegion;
                const matchesSearch = card.dataset.schoolSearch.toLocaleLowerCase().includes(searchTerm);
                card.hidden = !matchesLevel || !matchesRegion || !matchesSearch;
                if (!card.hidden) visibleCount += 1;
            });

            schoolResults.textContent = `Showing ${visibleCount} of ${schoolCards.length} schools`;
            schoolNoResults.classList.toggle('is-visible', visibleCount === 0);
        }

        schoolSearch.addEventListener('input', updateSchoolDirectory);
        schoolFilterButtons.forEach((button) => {
            button.addEventListener('click', () => {
                activeSchoolLevel = button.dataset.schoolFilter;
                schoolFilterButtons.forEach((filterButton) => {
                    filterButton.setAttribute('aria-pressed', String(filterButton === button));
                });
                updateSchoolDirectory();
            });
        });
        schoolRegionFilter.addEventListener('change', () => {
            activeSchoolRegion = schoolRegionFilter.value.toLocaleLowerCase();
            updateSchoolDirectory();
        });

        updateSchoolDirectory();
    }
</script>
</body>
</html>
