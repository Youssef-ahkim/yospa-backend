<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nouvelle demande de devis / démo — YoSpa</title>
</head>
<body style="margin:0;padding:0;background-color:#FAF8FC;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1A1626;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background-color:#FAF8FC;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background-color:#FFFFFF;border:1px solid #EAE4F2;border-radius:16px;overflow:hidden;">
                    <tr>
                        <td style="background-color:#7455A4;padding:24px 28px;color:#FFFFFF;">
                            <p style="margin:0;font-size:12px;letter-spacing:0.08em;text-transform:uppercase;opacity:0.85;font-weight:700;">
                                YoSpa • Nouvelle demande
                            </p>
                            <h1 style="margin:8px 0 0;font-size:20px;line-height:1.3;font-weight:700;color:#FFFFFF;">
                                {{ $quoteRequest->spa_name }}
                            </h1>
                            <p style="margin:6px 0 0;font-size:13px;color:#F0EAF7;">
                                Offre souhaitée : <strong>{{ strtoupper($quoteRequest->plan_interest) }}</strong>
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:24px 28px;">
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;font-size:14px;line-height:1.5;">
                                <tr>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#7A6F86;width:40%;vertical-align:top;">
                                        <strong>Nom complet</strong>
                                    </td>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#1A1626;vertical-align:top;">
                                        {{ $quoteRequest->full_name }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#7A6F86;vertical-align:top;">
                                        <strong>Spa / Établissement</strong>
                                    </td>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#1A1626;vertical-align:top;">
                                        {{ $quoteRequest->spa_name }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#7A6F86;vertical-align:top;">
                                        <strong>Email</strong>
                                    </td>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#1A1626;vertical-align:top;">
                                        <a href="mailto:{{ $quoteRequest->email }}" style="color:#7455A4;text-decoration:none;">{{ $quoteRequest->email }}</a>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#7A6F86;vertical-align:top;">
                                        <strong>Téléphone / WhatsApp</strong>
                                    </td>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#1A1626;vertical-align:top;">
                                        {{ $quoteRequest->phone }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#7A6F86;vertical-align:top;">
                                        <strong>Ville</strong>
                                    </td>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#1A1626;vertical-align:top;">
                                        {{ $quoteRequest->city ?: 'Non précisée' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#7A6F86;vertical-align:top;">
                                        <strong>Offre souhaitée</strong>
                                    </td>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#1A1626;vertical-align:top;">
                                        <span style="display:inline-block;padding:2px 10px;border-radius:999px;background-color:#F0EAF7;color:#7455A4;font-weight:700;font-size:12px;">
                                            {{ strtoupper($quoteRequest->plan_interest) }}
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#7A6F86;vertical-align:top;">
                                        <strong>Établissements / Équipe</strong>
                                    </td>
                                    <td style="padding:10px 0;border-bottom:1px solid #F0EAF7;color:#1A1626;vertical-align:top;">
                                        {{ $quoteRequest->branches_count }} / {{ $quoteRequest->team_size ?: '—' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:12px 0 4px;color:#7A6F86;vertical-align:top;">
                                        <strong>Message</strong>
                                    </td>
                                    <td style="padding:12px 0 4px;color:#1A1626;vertical-align:top;white-space:pre-line;">
                                        {{ $quoteRequest->message ?: 'Aucun message' }}
                                    </td>
                                </tr>
                            </table>

                            <div style="margin-top:28px;text-align:center;">
                                <a href="{{ rtrim((string) config('app.frontend_url', env('FRONTEND_URL', 'https://yospa.ma')), '/') }}/platform/quotes"
                                   style="display:inline-block;padding:12px 24px;background-color:#7455A4;color:#FFFFFF;text-decoration:none;border-radius:10px;font-size:14px;font-weight:600;">
                                    Voir dans l'administration YoSpa
                                </a>
                            </div>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:16px 28px;background-color:#FAF8FC;border-top:1px solid #EAE4F2;font-size:12px;color:#7A6F86;text-align:center;">
                            Vous pouvez répondre directement à cet e-mail pour contacter {{ $quoteRequest->full_name }}.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
