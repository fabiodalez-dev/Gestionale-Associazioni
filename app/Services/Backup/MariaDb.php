<?php

namespace App\Services\Backup;

use Spatie\DbDumper\Databases\MariaDb as Dumper;

/** mariadb-dump, con il dump in PHP di riserva. Il nome della classe finisce nel nome del file dentro l'archivio. */
class MariaDb extends Dumper
{
    use DumpDiRiserva;
}
