<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{$subject}</title>
</head>
<body style="font-family: Arial, Helvetica, sans-serif; background-color: #0f1115; color: #e8e8ea; margin: 0; padding: 24px;">
    <div style="max-width: 560px; margin: 0 auto; background-color: #171a21; border-radius: 10px; padding: 28px;">
        <h1 style="font-size: 20px; margin: 0 0 16px; color: #ffffff;">Password reset requested</h1>
        <p style="font-size: 14px; line-height: 1.6;">
            An administrator of your Phlix server has issued a password reset for the account
            <strong>{$username|escape:'html'}</strong>.
        </p>
        <p style="font-size: 14px; line-height: 1.6;">
            Your one-time reset token, valid for about {$minutes} minute{if $minutes != 1}s{/if}:
        </p>
        <p style="font-size: 16px; letter-spacing: 1px; background-color: #0f1115; border: 1px solid #2a2f3a; border-radius: 6px; padding: 12px 16px; font-family: 'Courier New', monospace; color: #ffd76a;">
            {$token}
        </p>
        <p style="font-size: 14px; line-height: 1.6;">
            Complete the reset by sending the token to the server's reset endpoint —<br>
            <code>POST /api/v1/auth/reset-password</code> with your username (or email), the token above,
            and your new password.{if $portal_url} The portal is at <a style="color:#7ab8ff;" href="{$portal_url|escape:'html'}">{$portal_url|escape:'html'}</a>.{/if}
        </p>
        <p style="font-size: 14px; line-height: 1.6;">
            If you did not request this, no action is needed — the token expires on its own.
            Until the reset completes (or an operator clears the flag from the CLI), the account
            cannot sign in.
        </p>
        <p style="font-size: 12px; color: #9aa0aa; margin-top: 24px;">
            Phlix Media Server &middot; {$year}
        </p>
    </div>
</body>
</html>
