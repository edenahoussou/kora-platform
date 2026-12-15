<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        // Activé seulement là où un jeton existe déjà (production) : ailleurs
        // la fiscalisation ne pourrait de toute façon pas aboutir, et la
        // validation exige le jeton pour activer l'intégration.
        $this->migrator->add('integrations.emecfEnabled', ! blank(config('emecf.token')));
    }
};
