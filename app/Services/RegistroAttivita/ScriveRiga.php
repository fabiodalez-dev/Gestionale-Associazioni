<?php

namespace App\Services\RegistroAttivita;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Actions\LogActivityAction;
use Spatie\Activitylog\Models\Activity;

/** Salva in ogni riga del registro l'associazione a cui appartiene (config activitylog.actions). */
class ScriveRiga extends LogActivityAction
{
    protected function beforeActivityLogged(Model $activity): void
    {
        parent::beforeActivityLogged($activity);

        if ($activity instanceof Activity) {
            $activity->setAttribute('associazione_id', AssociazioneDellaRiga::di($activity));
        }
    }
}
