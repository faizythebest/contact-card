<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

if (isLoggedIn()) {
    header('Location: index.php');
    exit;
}

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    $account = authenticateLogin($username, $password);
    if ($account !== null) {
        completeLogin($account['username'], $account['isAdmin'], $account['employeeId']);
        header('Location: index.php');
        exit;
    }

    usleep(350000);
    $error = 'Incorrect username or password.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Login | Contact Card Database</title>
  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      display: grid;
      place-items: center;
      padding: 24px;
      font-family: Arial, Helvetica, sans-serif;
      background: linear-gradient(145deg, #dce3ea, #b8c7d6);
      color: #102a43;
    }
    .login-card {
      width: 100%;
      max-width: 390px;
      background: #fff;
      border: 1px solid #9fb3c8;
      border-radius: 7px;
      box-shadow: 0 16px 40px rgba(16, 42, 67, 0.18);
      overflow: hidden;
    }
    .login-header { background: #1f3a52; color: #fff; padding: 24px 28px; }
    .login-header h1 { margin: 0 0 5px; font-size: 21px; }
    .login-header p { margin: 0; color: #d9e2ec; font-size: 13px; }
    form { padding: 27px 28px 30px; }
    label { display: block; margin: 0 0 6px; font-size: 12px; font-weight: bold; }
    input {
      width: 100%;
      padding: 10px 11px;
      margin-bottom: 17px;
      border: 1px solid #829ab1;
      border-radius: 3px;
      font-size: 14px;
    }
    input:focus { outline: 2px solid #90cdf4; border-color: #1e6fa8; }
    button {
      width: 100%;
      padding: 10px;
      border: 1px solid #145380;
      border-radius: 3px;
      background: #1e6fa8;
      color: #fff;
      font-size: 14px;
      font-weight: bold;
      cursor: pointer;
    }
    button:hover { background: #145380; }
    .error {
      margin-bottom: 17px;
      padding: 9px 10px;
      border: 1px solid #feb2b2;
      border-radius: 3px;
      background: #fff5f5;
      color: #9b1c1c;
      font-size: 12px;
    }
  </style>
</head>
<body>
  <main class="login-card">
    <div class="login-header">
      <h1>Contact Card Database</h1>
      <p>Sign in to manage contacts and reminders.</p>
    </div>
    <form method="post" action="login.php" autocomplete="on">
      <?php if ($error !== ''): ?>
        <div class="error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>
      <label for="username">Username or authorized email</label>
      <input id="username" name="username" type="text" required autofocus autocomplete="username">
      <label for="password">Password</label>
      <input id="password" name="password" type="password" required autocomplete="current-password">
      <button type="submit">Sign In</button>
    </form>
  </main>
</body>
</html>

