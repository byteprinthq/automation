# Changelog

## 1.1.0

- A rule can go two ways: "If … otherwise", with steps on both sides
- A step "Wait until …" holds the rule until something is true, for at most as long as you say
- "Only if" takes up to eight conditions, all of them or at least one: server on or off, players, hours, days, CPU, memory, disk, running time, a recent backup
- New ways to start: enough players are online, the server has been off for a while, it was installed or reinstalled
- The next run of a timed rule can be left out, and taken back
- A rule is shown as a list: when, only if, then
- "Test it" says whether the rule would run now, what each condition sees and which side it would take
- The history says what the conditions saw, why a step waited and why a run was left out
- A rule waits while a backup, a schedule of the panel or one of our other extensions is busy with the server
- A rule that keeps setting itself off is left out, and "Run now" has the same hourly limit as the rules themselves
- Rules of 1.0 go on as they were. Back on 1.0, rules made with 1.1 are kept and switched off

## 1.0.4

- Security: the step that calls a web address now always connects to the address it checked, and refuses when another one answered. Please update
- Only web addresses with a plain name or an IP address are taken; a name with other letters has to be written in its "xn--" form
- Of an answer only the number is read, so a huge or endless answer takes no memory and no disk space

## 1.0.3

- A node that does not answer no longer holds up the schedules of the panel: rules and looks happen in the queue, each node is asked once, and a silent one is left out for a moment, with "The node of this server did not answer" in the history of its rules
- The nightly tidying only runs when there is something to tidy, at a minute of its own

## 1.0.2

- No rule gets at the folder .factorio of the extension Factorio
- Nor at the folder .files-uploads, where Files keeps uploads that are not finished
- The words of its pages come with them instead of from the panel, so a page no longer waits for the panel a second time
- In a long list the rows keep their height and the list scrolls, instead of the rows being pressed together

## 1.0.1

- The browser's back button leads from a rule or its history back to the rules instead of leaving the page.
- A rule you are writing is no longer lost without a question when you go somewhere else or close the tab.
- The folders of Terraria, Palworld and Templates are left alone too.
- Every page of the panel starts faster: the addresses of Automation are only read when somebody asks for them

## 1.0.0

- Rules get at no folder of any installed extension, also of ones added later
- With Zrzur Bot: messages of rules through Zrzur, failures to the maker
- A rule made before a plan changed skips what the plan withholds and says so; closed servers are not watched; nothing runs every minute while there is nothing to do
- Works with Plans: rules, actions and console rules per group of eggs
- Rules: when, only if, then, with ready ones to take
- Test run, run by hand, history of each rule
- Rules as a file, schedules of the panel as rules
- Folders of other extensions and folders that are links are closed to rules
- Sentences say when a restart after a warning really happens and in which time zone; a failure says what to do next
- Mails go to whoever made the rule, or to the owner of the server
- A crash right after a wanted restart is seen as well
- What players write in the chat of Minecraft starts no rule, unless it is wanted
- Work in the background no longer lets the memory of the panel's queue grow from hour to hour
- Folders with 50,000 files no longer fill the memory of the panel's queue when old files are looked for
- Rules by the clock keep to their hour on panels that do not run in UTC
