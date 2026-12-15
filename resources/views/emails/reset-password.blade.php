<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Atur Ulang Password — DRC Stock Control</title>
</head>
<body bgcolor="#EEF1F5" style="background-color:#EEF1F5; padding:0; font-family:Arial, Helvetica, sans-serif; color:#14202E; -webkit-text-size-adjust:100%;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#EEF1F5" style="background-color:#EEF1F5;">
        <tr>
            <td align="center" style="padding:28px 12px;">
                <table role="presentation" width="560" cellpadding="0" cellspacing="0" border="0" bgcolor="#FFFFFF" style="width:100%; max-width:560px; background-color:#FFFFFF; border:1px solid #DDE3EA;">
                    {{-- HEADER KORPORAT NAVY --}}
                    <tr>
                        <td bgcolor="#0F1E33" style="background-color:#0F1E33; border-bottom:3px solid #0B5CAD; padding:20px 28px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td width="34" valign="middle">
                                        <table role="presentation" width="34" height="34" cellpadding="0" cellspacing="0" border="0" bgcolor="#0B5CAD" style="background-color:#0B5CAD;">
                                            <tr>
                                                <td align="center" valign="middle" style="font-family:Arial, Helvetica, sans-serif; font-size:18px; font-weight:bold; color:#FFFFFF; line-height:34px;">
                                                    D
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                    <td valign="middle" style="padding-left:12px;">
                                        <div style="font-family:Arial, Helvetica, sans-serif; font-size:15px; font-weight:bold; color:#FFFFFF; letter-spacing:0.4px; line-height:1.25;">
                                            DRC STOCK CONTROL
                                        </div>
                                        <div style="font-family:Arial, Helvetica, sans-serif; font-size:12px; color:#AAB7C9; line-height:1.35;">
                                            PT. Dian Raya Cipta · Manufacturing Execution &amp; Inventory
                                        </div>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- ISI PESAN UTAMA --}}
                    <tr>
                        <td align="left" style="padding:28px 28px 24px 28px; font-family:Arial, Helvetica, sans-serif; color:#14202E;">
                            <div style="font-size:17px; font-weight:bold; color:#0F1E33; line-height:1.35; padding-bottom:12px;">
                                Halo, {{ $userName }}
                            </div>

                            <div style="font-size:14px; color:#334155; line-height:1.6; padding-bottom:22px;">
                                Kami menerima permintaan pengaturan ulang password untuk akun <strong>DRC Stock Control</strong> Anda (<span style="color:#0F1E33;">{{ $email }}</span>). Tekan tombol di bawah ini untuk membuat password baru:
                            </div>

                            {{-- TOMBOL CTA RAMAH KLIEN EMAIL --}}
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td align="center" style="padding:4px 0 24px 0;">
                                        <table role="presentation" cellpadding="0" cellspacing="0" border="0" bgcolor="#0B5CAD" style="background-color:#0B5CAD;">
                                            <tr>
                                                <td align="center" valign="middle" style="padding:13px 28px;">
                                                    <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" style="font-family:Arial, Helvetica, sans-serif; font-size:14px; font-weight:bold; color:#FFFFFF; text-decoration:none; display:inline-block;">
                                                        Atur Ulang Password
                                                    </a>
                                                </td>
                                            </tr>
                                        </table>
                                    </td>
                                </tr>
                            </table>

                            {{-- KOTAK INFORMASI MASA BERLAKU --}}
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F5F7FA" style="background-color:#F5F7FA; border:1px solid #DDE3EA; border-left:3px solid #0B5CAD;">
                                <tr>
                                    <td align="left" style="padding:12px 16px; font-family:Arial, Helvetica, sans-serif; font-size:12.5px; color:#46566A; line-height:1.55;">
                                        <div style="padding-bottom:6px;">
                                            <strong style="color:#14202E;">Masa berlaku tautan:</strong> {{ $expire }} menit sejak email ini dikirim.
                                        </div>
                                        <div>
                                            Jika Anda tidak merasa mengajukan permintaan reset password ini, abaikan email ini. Password akun Anda tetap aman dan tidak berubah.
                                        </div>
                                    </td>
                                </tr>
                            </table>

                            <div style="padding-top:22px; padding-bottom:18px; font-size:13.5px; color:#334155; line-height:1.55;">
                                Hormat kami,<br>
                                <strong style="color:#0F1E33;">Tim PPIC · PT. Dian Raya Cipta</strong>
                            </div>

                            {{-- TAUTAN CADANGAN --}}
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-top:1px solid #DDE3EA;">
                                <tr>
                                    <td align="left" style="padding-top:16px; font-family:Arial, Helvetica, sans-serif; font-size:11.5px; color:#6A788A; line-height:1.55; word-break:break-all; overflow-wrap:anywhere;">
                                        Jika tombol <strong>Atur Ulang Password</strong> di atas tidak dapat diklik, salin dan tempel alamat berikut ke browser Anda:<br>
                                        <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" style="color:#0B5CAD; text-decoration:underline; word-break:break-all; overflow-wrap:anywhere;">{{ $url }}</a>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    {{-- FOOTER --}}
                    <tr>
                        <td align="center" bgcolor="#F5F7FA" style="background-color:#F5F7FA; border-top:1px solid #DDE3EA; padding:16px 28px; font-family:Arial, Helvetica, sans-serif; font-size:11.5px; color:#6A788A; line-height:1.5;">
                            <div>Email ini dikirim otomatis oleh sistem DRC Stock Control. Mohon tidak membalas email ini.</div>
                            <div style="padding-top:4px; color:#46566A;">&copy; {{ date('Y') }} PT. Dian Raya Cipta. Seluruh hak cipta dilindungi.</div>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>