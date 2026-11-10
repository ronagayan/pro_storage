<?php
declare(strict_types=1);

/**
 * One-time installer. Open it once in the browser, then DELETE this file.
 *  1. generates the password hash + secret to paste into config.php
 *  2. creates the tables and seed data (44 slots, 30 tags, brands, settings)
 */

use App\Config;
use App\Db;
use App\Installer;

require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$messages = [];
$errors = [];
$hash = '';

$configPath = Config::path();
$dbOk = false;
$locked = false;
if ($configPath !== null) {
    try {
        Config::all();
        Db::pdo();
        $dbOk = true;
        // Once a device is paired the installer locks itself.
        try {
            $locked = (int)Db::val('SELECT COUNT(*) FROM devices') > 0;
        } catch (Throwable) {
            $locked = false; // tables do not exist yet
        }
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'hash') {
        $pw = (string)($_POST['password'] ?? '');
        if (strlen($pw) < 8) {
            $errors[] = 'הסיסמה צריכה להיות באורך 8 תווים לפחות.';
        } else {
            $hash = password_hash($pw, PASSWORD_DEFAULT);
        }
    } elseif ($action === 'install') {
        if ($locked) {
            $errors[] = 'ההתקנה כבר בוצעה ויש מכשירים מחוברים. מחקו את install.php.';
        } elseif (!$dbOk) {
            $errors[] = 'אין חיבור למסד הנתונים — בדקו את config.php.';
        } else {
            try {
                $messages = Installer::run();
            } catch (Throwable $e) {
                $errors[] = 'ההתקנה נכשלה: ' . $e->getMessage();
            }
        }
    }
}
$secret = bin2hex(random_bytes(32));
?>
<!doctype html>
<html lang="he" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>התקנה · Promaker Stock</title>
<style>
  body { font-family: system-ui, "Segoe UI", Arial, sans-serif; background: #f3f4f1; color: #1b1d1a; margin: 0; padding: 16px; line-height: 1.5; }
  main { max-width: 640px; margin: 0 auto; }
  section { background: #fff; border: 1px solid #dcdfd8; border-radius: 12px; padding: 16px; margin-bottom: 16px; }
  h1 { font-size: 22px; } h2 { font-size: 17px; margin: 0 0 8px; }
  input[type=password] { width: 100%; box-sizing: border-box; min-height: 48px; font-size: 16px; padding: 8px 12px; border: 1px solid #b9bdb3; border-radius: 8px; }
  button { min-height: 48px; padding: 0 20px; font-size: 16px; border: 0; border-radius: 8px; background: #1f5f4a; color: #fff; margin-top: 8px; cursor: pointer; }
  code, pre { direction: ltr; text-align: left; background: #f0f1ed; border-radius: 6px; padding: 2px 6px; font-size: 13px; word-break: break-all; white-space: pre-wrap; display: block; margin: 6px 0; }
  .ok { color: #17663f; } .err { color: #a3261b; font-weight: 600; }
</style>
</head>
<body>
<main>
  <h1>התקנת Promaker Stock</h1>

  <?php foreach ($errors as $e): ?><p class="err"><?= $h($e) ?></p><?php endforeach; ?>
  <?php if ($messages): ?>
    <section><h2 class="ok">בוצע</h2><?php foreach ($messages as $m): ?><div><?= $h($m) ?></div><?php endforeach; ?>
      <p class="err">עכשיו מחקו את הקובץ public/install.php מהשרת.</p></section>
  <?php endif; ?>

  <section>
    <h2>1. סיסמת האפליקציה</h2>
    <p>בחרו סיסמה, צרו ממנה hash והדביקו אותו ב-<b>config.php</b> בשדה <b>app_password_hash</b>. הסיסמה עצמה לא נשמרת בשום מקום.</p>
    <form method="post">
      <input type="hidden" name="action" value="hash">
      <input type="password" name="password" autocomplete="new-password" placeholder="סיסמה (8 תווים לפחות)" required minlength="8">
      <button type="submit">צור hash</button>
    </form>
    <?php if ($hash !== ''): ?>
      <p>app_password_hash:</p><code><?= $h($hash) ?></code>
    <?php endif; ?>
    <p>ערך אקראי מוצע ל-<b>app_secret</b>:</p><code><?= $h($secret) ?></code>
  </section>

  <section>
    <h2>2. מסד הנתונים</h2>
    <?php if ($configPath === null): ?>
      <p class="err">לא נמצא config.php. העתיקו את config.example.php ל-config.php (תיקייה אחת מעל public) ומלאו את פרטי ה-DB.</p>
    <?php elseif (!$dbOk): ?>
      <p class="err">config.php נמצא, אבל אין חיבור למסד הנתונים.</p>
    <?php elseif ($locked): ?>
      <p class="ok">ההתקנה כבר בוצעה. מחקו את install.php.</p>
    <?php else: ?>
      <p class="ok">החיבור למסד הנתונים תקין.</p>
      <form method="post">
        <input type="hidden" name="action" value="install">
        <button type="submit">צור טבלאות ונתוני בסיס</button>
      </form>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
