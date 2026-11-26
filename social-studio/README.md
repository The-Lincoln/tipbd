# Social Studio (PHP)

A separate PHP/SQLite social copywriting studio for TIPBD. It coexists with the existing Vite/Supabase application and does not replace its current dashboard. Open `/social-studio/` on a PHP-capable web server.

## Requirements

- PHP 8.1+ with PDO_SQLite, cURL, and Sodium extensions
- HTTPS for production OAuth callbacks
- A writable `social-studio/data/` directory (created automatically)
- An OpenAI-compatible chat-completions API key for AI drafting

## Server environment

Configure these values in the web-server/PHP process environment (never commit secrets):

```dotenv
STUDIO_APP_KEY=long-random-private-secret
STUDIO_DB_PATH=/absolute/path/outside-web-root/social-studio.sqlite
LLM_API_KEY=your-provider-key
LLM_API_URL=https://api.openai.com/v1/chat/completions
LLM_MODEL=gpt-4o-mini
GOOGLE_CLIENT_ID=...
GOOGLE_CLIENT_SECRET=...
GOOGLE_REDIRECT_URI=https://your-domain.example/social-studio/oauth.php?provider=gmail
FIGMA_CLIENT_ID=...
FIGMA_CLIENT_SECRET=...
FIGMA_REDIRECT_URI=https://your-domain.example/social-studio/oauth.php?provider=figma
STUDIO_REMINDER_EMAIL=editor@example.com
```

Generate `STUDIO_APP_KEY` from a cryptographically secure random source. Register the exact redirect URIs with Google Cloud and Figma. Google OAuth must request Gmail send permission; configure the consent screen and test-user access as required by your Google project. The app requests `gmail.send` and basic profile/email scopes. Figma requests file content/metadata read scopes. Grant only the access appropriate for the workspace.

Use a local untracked `.env` only if your PHP runtime explicitly loads it; PHP does not load dotenv files by default. Keep the SQLite database outside the public web root in production, restrict filesystem permissions, and back it up securely. OAuth access/refresh tokens are encrypted with Sodium using `STUDIO_APP_KEY`; losing/changing that key requires reconnecting the providers.

## AI writing agent

The PHP agent supports `draft`, `rewrite`, `hooks`, `shorten`, and `hashtags` skills. It sends a constrained system instruction and the selected platform, tone, brand guidance, and brief to an OpenAI-compatible API. AI copy is returned as editable text; there is no auto-publishing. Set `LLM_API_URL` and `LLM_MODEL` to use a compatible hosted or self-hosted model.

## Gmail and Figma integrations

- **Gmail:** OAuth connect, token refresh, and send the current draft using the Gmail API. Messages are sent only after the user presses “Email draft” and confirms a recipient.
- **Figma:** OAuth connect and import a file's metadata as context for the writing brief. Paste a Figma file/design URL; the connected user must have permission to access it.
- Disconnect controls delete the saved encrypted credentials. Revoke app access separately in the provider's account settings if needed.

## Scheduled tasks

Scheduling stores a future post/reminder in SQLite. This starter does not publish to social networks because no platform publishing APIs/accounts are configured. Add a cron entry to email reminders through the connected Gmail account:

```cron
* * * * * /usr/bin/php /path/to/repository/social-studio/cron.php
```

Set `STUDIO_REMINDER_EMAIL` to the intended editor. The cron command processes up to 25 due reminders per run and records successful sends; it does not mark content as published.

## Run locally

From the repository root, with the required PHP extensions installed:

```bash
php -S 127.0.0.1:8000 -t .
```

Then visit `http://127.0.0.1:8000/social-studio/`. OAuth requires publicly reachable HTTPS callback URLs; localhost is suitable for the editor/database preview but not a production OAuth setup.
