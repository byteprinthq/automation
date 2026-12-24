<?php

return [
    'rules' => 'Regeln pro Server',
    'rules_help' => '0: keine eigene Grenze. Die Zahl in den Einstellungen von Automation gilt immer auch, die niedrigere zählt.',
    'actions' => 'Was eine neue Regel tun darf',
    'actions_help' => 'Regeln, die einen Schritt schon haben, behalten ihn.',
    'actions.command' => 'Befehl senden',
    'actions.message' => 'Nachricht an die Spieler schreiben',
    'actions.start' => 'Server starten',
    'actions.stop' => 'Server stoppen',
    'actions.restart' => 'Server neu starten',
    'actions.backup' => 'Backup erstellen',
    'actions.files' => 'Alte Dateien löschen',
    'actions.web' => 'Webadresse aufrufen',
    'actions.mail' => 'E-Mail senden',
    'console' => 'Regeln, die auf die Konsole reagieren',
    'console_help' => 'Eine neue Regel darf beginnen, wenn eine Zeile in der Konsole erscheint.',
    'closing.rules' => 'Vorhandene Regeln bleiben erhalten, starten aber nicht, solange es geschlossen ist.',
];
