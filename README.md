# Automation

When this happens, do that. Rules for your server, put together by choosing, without ever seeing a cron line.

Made by [Zrzur](https://zrzur.com), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

![The Automation page with five rules, each written as one sentence](art/page.webp)

## What you get

A page "Automation" on every server. A rule is read from top to bottom: **when** something happens, **only if** you like, **then** one step after the other.

- **When**: at a time (days, hours, an interval, with the next five times shown in your time zone), the server started, stopped or crashed, CPU,
  memory or disk usage is over a value for some minutes, a text appears in the console, nobody is online for some minutes, so many players are online,
  the server has been off for a while, it was installed or reinstalled, a backup finished or failed, or only by hand.
- **Only if**: up to eight conditions, of which all or at least one must hold: server on or off, players online, hours, days, CPU, memory or disk usage,
  running time, a backup young enough. And no more than so many times in so many minutes.
- **If … otherwise** and **Wait until**: two ways through one rule, and a step that waits until something holds, for as long as you allow.
- **Then**: send a command, tell the players, start, stop or restart with a countdown in the game, make a backup, delete old files after a look at which,
  call a web address, email the owner of the server, wait, or run another rule. Up to 15 steps.
- **Ready ones** to take with one press: restart every night with warnings, start again after a crash and tell you, at most three times an hour, backup and then restart,
  stop when nobody plays, clear old logs, a message every hour, an email when memory or disk is nearly full or a backup failed.
- **Test it** says whether the rule would run now and what each condition sees, then each step, without doing anything. **Run now** does it.
- **Leave out the next run** of a timed rule, and take it back if you like.
- **A history** of each rule: when, why, each step, how long it took, what the conditions saw, why a run was left out, and in plain words what went wrong.
- **Rules as a file**, to save or to take to another server. They come in switched off.
- **Take over the schedules of the panel** as rules. The schedules stay as they are; the panel's own page works as before.

## Every feature in pictures

### Take a ready rule

A server with no rules offers ready ones. Use one as it is, or change it first.

![The ready rules, such as a nightly restart and a start after a crash](art/ready.webp)

The editor shows the rule as a list, above the choices it is made of.

![A ready rule opened in the editor](art/editor.webp)

### Make your own rule

Choose when it happens, only if you like, then the steps.

![A new rule with the choices for "When"](art/new.webp)

### Two ways through one rule

"If … otherwise" holds steps on both sides, and "Wait until" holds the rule back until something is true. The list above the choices shows it as it will run.

![A rule with conditions and two sides](art/branch.webp)

### Try it before it counts

"Test it" shows what would happen now, without doing it.

![The preview of what would happen now](art/trial.webp)

"Run now" does it, after a question.

![The question before a rule runs now](art/run.webp)

### See what happened

Each rule keeps a history: when, why, and how long it took.

![The history of a rule](art/history.webp)

### Set the limits for the panel

![The Automation settings in the admin area](art/admin.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The Automation page in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The Automation page on a phone">

In English, Arabic, German, French, Spanish, Russian and Chinese.

## With Zrzur Bot

Without Zrzur Bot nothing changes. With it, the step "Send a message" reaches a person through Zrzur or by email, as they chose under Notifications (a text over 500 characters goes by email). The maker of a rule hears privately when a run of it failed, at most once an hour for each rule, and when the rule switched itself off.

## With Plans

With the extension Plans you decide per group of eggs whether Automation is there at all, how many rules a server may have (the lower of the plan and the
setting counts), which actions a new rule may get and whether it may begin with a line of the console. Lowering takes nothing away: rules keep what they
have. While Automation is closed for a server its page is gone and its rules do not start. Without Plans nothing changes.

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/byteprinthq/automation/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our free page [Byteprint](https://github.com/byteprinthq/byteprint#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [byp](https://github.com/byteprinthq/byteprint) is our free tool for the machine the panel runs on. It installs, updates and takes back:

    byp install https://github.com/byteprinthq/automation

The queue worker and the scheduler of the panel have to run, as the panel itself needs them.

## Settings

Admin, Extensions, Automation:

| Setting | At the start | |
| --- | --- | --- |
| Rules per server | 20 | Rules that are there already stay |
| Shortest pause, in minutes | 5 | Between two times of the same rule |
| What rules may do | everything | A step that is not allowed any more ends the rule there and says so |
| Rules may wait for a text in the console | on | See below for what it costs |
| Most answers of one rule in an hour | 20 | One that runs more often is switched off, and the owner of the server gets an email |
| Keep the history, in days | 30 | And no more than 200 entries of each rule |

## Rights

| Right | |
| --- | --- |
| `ext.automation.view` | See the rules and their history |
| `ext.automation.manage` | Make, change, switch and delete rules, files with rules, schedules |
| `ext.automation.run` | Run a rule by hand and stop it |

A rule can only do what the person who saved it last, or switched it on last, may do on this server: console, power, backups, files. That is asked again at
every run and before every step. If the person was removed or lost a right, the rule switches itself off and says so, and the owner gets an email.

## What leaves your panel

Nothing by itself. Only a step "Call a web address" calls the address a person wrote into it, from the panel, over https, never an address inside your own
network, without following it elsewhere. It sends the text of that step, or the name of the server, the rule and the time. A line of the console is sent only where you
write `{line}`; it is kept encrypted until that run ends, and the history has only the text the rule waited for. Emails go out the way your panel
sends its own. Addresses are stored encrypted and shown in full only to
somebody who edits the rule, because many of them are as good as a password. A file with rules contains them in plain text.

## Good to know

- **What it costs.** Once a minute each node that has servers with such rules gets one question for all of its servers. For the console, each running server
  with such a rule is asked for its last 100 lines three times a minute. More than about 100 lines in 20 seconds means that some are not seen; the page
  says so when that happened.
  All of this happens in the queue of the panel, so a node that does not answer never holds up the schedules of the panel; it is left out for a moment.
  A rule that asks whether the server is on is then left out that once, and its history says why.
- **A warning comes first.** A rule at 04:00 that warns the players for ten minutes restarts at 04:10, and the sentence of the rule says that time.
- **Mails** go to whoever made the rule, at the address of their account, or to the owner of the server if you choose that. The panel itself does not confirm
  addresses. Mails about a rule that switched itself off or reached its limit go to the owner.
- **A crash** is not reported by the node, so it is concluded: the server went off, nobody stopped it in the panel or with a rule or schedule, and its last
  lines do not say goodbye. That takes two to three minutes. The node itself often starts a crashed server again before that. The start of
  the ready rule is then "Skipped", because the server is on already, and the mail goes out all the same.
- **Two changes within one minute** can be missed when the server is back in the same state, except a restart, which shows in its running time.
- **Players** are counted by Minecraft Java servers themselves, and for other games by the extension [Players](https://github.com/byteprinthq/players).
  A number that cannot be known is never taken for "nobody".
- **Somebody else at work.** Before a rule sends a command, switches the server, backs it up or deletes files, it waits while a backup, a schedule of the
  panel or one of our other extensions is busy with that server, for half an hour at most.
- **A rule that sets itself off**, directly or through another rule, is left out after a few rounds. "Run now" has the same hourly limit as a rule.
- **Going back to 1.0** keeps the rules made with 1.1 but leaves them switched off with nothing to run; 1.1 finds them again as they were.
- **No rule runs beside itself**, and only one rule at a time switches a server on or off. Rules can call each other three deep and never in a circle.
- **Nothing is sent twice.** If the panel is interrupted in the middle of a step, the step is not repeated and the history says so.
- **When the queue of the panel is busy**, everything comes later: warnings before a restart say the time that is really left.
- If the panel was away for more than 10 minutes, a time is left out instead of being made up for.
- **Summer time**: a time that does not exist on that day comes an hour later, one that comes twice counts once.
- While a server is suspended, being installed or moved, its rules do nothing. If a node does not answer, a run waits about four minutes for it.
- **Old files** are deleted, not moved, unless the extension Trash is there to keep them. Only files directly in the folder you give, never folders, no more
  than 500 at once. Folders that are links are not followed, and the folders in which other extensions keep their things (`.trash`, `.backups-plus`, `.network`,
  `.rusttools`, `.worlds`, `.games`, `.market`, `.versions`) are closed to rules.
- **Backups.** At the limit a backup step fails, unless you choose that the oldest backup that is not locked makes room. A schedule you copy keeps
  doing what it did in the panel, which is to replace the oldest one; the dialog says so.
- **Players can write into the console** through the chat. For Minecraft, rules leave out what players write there, unless you switch that off. It knows the
  usual forms, not those of every chat plugin. For other games it is not known, and the page says so. Think twice before a text stops the server.
- The panel's own activity page shows its sentences only in English. For any other language it needs the extension [Languages](https://github.com/byteprinthq/languages); the pages of this extension do not.

## Remove it

    byp remove automation

The rules and their history are deleted with it, and nothing is left on the servers. The lines in the activity log of the panel stay, and the
panel's list of failed jobs may show one line for a look that was still waiting. **Export your rules first** if
you want to keep them.

If you switched the extension off before, the panel does not tell it that it is being removed, and its tables stay. Switch it on again first, or delete them by hand:
`automation_servers`, `automation_runs` and `automation_rules`, in this order, and in `migrations` the row that ends in `create_automation_tables`.

## Build it yourself

    byp dev

Tests: `tests/units.php` for times and checks, `tests/more.php` for conditions, branches and what 1.1 added, `tests/web.php` for the web step, `tests/keys.mjs` for words, `tests/rules.php` for every route and whole runs on a real panel and node, with a
server that only pretends to be the game.

## Made by Zrzur

This is part of [Byteprint](https://github.com/byteprinthq), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
