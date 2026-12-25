<?php

namespace App\Services\Backup;

use Spatie\DbDumper\Databases\MySql as Dumper;

/** mysqldump, con il dump in PHP di riserva. Il nome della classe finisce nel nome del file dentro l'archivio. */
class MySql extends Dumper
{
    use DumpDiRiserva;
}
