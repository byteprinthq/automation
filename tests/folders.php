<?php

// The folders of other extensions are closed to rules: by the list, and by the rule ".<id>" for every installed one.
// docker cp . <panel>:/tmp/wire-automation && docker exec <panel> php /tmp/wire-automation/tests/folders.php
declare(strict_types=1);

use Automation\Shape;
use Pterodactyl\Services\Extensions\ExtensionRepository;

require __DIR__.'/stand.php';

foreach (['.appsx', '.arktools', '.cfxtools', '.saves', '.zomboidtools', '.trash', '.games'] as $folder) {
    is("$folder is closed", true, Shape::closed("/logs/../$folder/old"));
}
foreach (app(ExtensionRepository::class)->discovered()->keys() as $id) {
    is("the folder of $id", ! in_array($id, ['cache', 'config', 'local', 'node', 'steam'], true), Shape::closed(".$id"));
}
foreach (['logs', 'plugins/.saves', '.config', '.cache', '.Saves'] as $folder) {
    is("$folder is open", false, Shape::closed($folder));
}
done();
