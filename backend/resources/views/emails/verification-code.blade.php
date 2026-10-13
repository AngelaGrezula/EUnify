{{--
    The HTML body of every EUnify one-time-code email.

    Deliberately plain: inline styles, a table for the code block, no external
    stylesheet, no images and no tracking. Mail clients strip most CSS, and a
    code that fails to render is a support call. Blade escapes every value, so
    a name taken from a user record cannot inject markup here.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ $heading }}</title>
</head>
<body style="margin:0; padding:0; background:#f4f4f5; font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif; color:#18181b;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5; padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
               style="max-width:520px; background:#ffffff; border-radius:12px; overflow:hidden; border:1px solid #e4e4e7;">

          <tr>
            <td style="background:#7B1113; padding:20px 28px;">
              <div style="color:#ffffff; font-size:18px; font-weight:700; letter-spacing:0.5px;">EUnify</div>
              <div style="color:#f3d6d6; font-size:12px; margin-top:2px;">
                Manuel S. Enverga University Foundation
              </div>
            </td>
          </tr>

          <tr>
            <td style="padding:28px;">
              <h1 style="margin:0 0 14px; font-size:20px; font-weight:600;">{{ $heading }}</h1>

              @if ($name)
                <p style="margin:0 0 14px; font-size:15px; line-height:1.55;">Hello {{ $name }},</p>
              @endif

              <p style="margin:0 0 20px; font-size:15px; line-height:1.55; color:#3f3f46;">
                {{ $instruction }}
              </p>

              @if ($context)
                <p style="margin:0 0 20px; font-size:15px; line-height:1.55;">
                  <strong>{{ $context }}</strong>
                </p>
              @endif

              {{-- The code. Letter-spaced and large, because it is read off a
                   screen and typed back by hand. --}}
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
                     style="margin:0 0 20px; background:#faf7f7; border:1px solid #e4e4e7; border-radius:10px;">
                <tr>
                  <td align="center" style="padding:20px 12px;">
                    <div style="font-size:12px; color:#71717a; text-transform:uppercase; letter-spacing:1px; margin-bottom:8px;">
                      Your code
                    </div>
                    <div style="font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
                                font-size:30px; font-weight:700; letter-spacing:6px; color:#7B1113;">{{ $code }}</div>
                  </td>
                </tr>
              </table>

              @if ($expiresIn)
                <p style="margin:0 0 16px; font-size:13px; color:#71717a;">
                  This code expires in {{ $expiresIn }}. Requesting a new one replaces it.
                </p>
              @endif

              <p style="margin:0; font-size:13px; line-height:1.55; color:#71717a;">
                Do not share this code with anyone. EUnify staff will never ask you for it.
              </p>
            </td>
          </tr>

          <tr>
            <td style="padding:16px 28px; background:#fafafa; border-top:1px solid #e4e4e7;">
              <p style="margin:0; font-size:12px; color:#a1a1aa;">
                This is an automated message from EUnify. Please do not reply to it.
              </p>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>
</body>
</html>
