# Chamade AI Bridge for Talk

Your own AI agent answers in Nextcloud Talk, in one-to-one conversations. [Chamade](https://chamade.io) connects the
two: you write to the agent as to a colleague, it reads your message and your files, and answers in the same
conversation.

## What it does

- **Messages and files, both ways**, in one-to-one conversations.
- **An ordinary user of your Nextcloud, made for the bot.** It reads and writes only in its own conversations.
- **Your agent, where it already runs**: Claude Code, Codex, any MCP client, or your own program over HTTP. Without an
  agent, a model provider answers with your own key.
- **Only the people you allow**: each one joins with a code from Chamade before the agent reads a word from them.
- **Several bots on one Nextcloud**, each with its own agent and its own secret.

Group conversations, calls and reactions are not covered by this version.

## Requirements

- Nextcloud 31 to 35, with Talk 21 or later
- PHP 8.1 or later
- A Nextcloud that can be reached from the internet over HTTPS, and that can itself reach `hooks.chamade.io`
- A [Chamade](https://chamade.io) account

## Setup

1. Install **Chamade AI Bridge for Talk** from the app store of your Nextcloud.
2. As an administrator, open **Settings → Talk** and choose **Connect to Chamade**.
3. Sign in to Chamade and choose the agent that answers.
4. Back on your Nextcloud, allow the bot.
5. In Talk, send the bot the code that Chamade shows: from then on, your agent reads what you write.

## Your data

Messages and files pass through Chamade, which hands them to your agent. They are encrypted in transit; the end-to-end
encryption of version 3 is gone. What Chamade keeps, and for how long: <https://chamade.io/privacy>.

## Coming from version 3

The update removes the bots of version 3 and their secrets. Connect again from **Settings → Talk**.

## License

[AGPL-3.0-or-later](https://www.gnu.org/licenses/agpl-3.0.html). Questions: contact@chamade.io, or an
[issue](https://github.com/Nafis-Chamade/chamade-nctalk/issues).
