<?php

namespace Condoedge\Crm\Models;

use Condoedge\Crm\Facades\InscriptionModel;
use Condoedge\Crm\Facades\InscriptionTypeEnumGlobal;
use Condoedge\Utils\Models\Model;
use Illuminate\Support\Facades\Storage;

/**
 * It's used to create a template for the inscription with certain parameters.
 * It have a code that is used to generate a short link for the inscription.
 * When the user access to the short link, the inscription is created with the parameters from the short link.
 * It's a good way to have a pre-filled inscription form to generate links for each team
 * (without creating one inscription per each user needing to send parameters throught the inscription process).
 */
class InscriptionShortLink extends Model
{
    use \Condoedge\Crm\Models\BelongsToEventTrait;
    use \Condoedge\Crm\Models\BelongsToPersonTrait;
    use \Kompo\Auth\Models\Teams\BelongsToTeamTrait;
    protected $table = 'inscriptions_short_links';

    public function getCasts()
    {
        $casts = parent::getCasts();
        $casts['type'] = InscriptionTypeEnumGlobal::getEnumClass();
        return $casts;
    }

    public static function getOrCreateShortLink($teamId, $personId, $eventId, $type)
    {
        $shortLink = static::where('team_id', $teamId)
            ->where('person_id', $personId)
            ->where('event_id', $eventId)
            ->where('type', $type)
            ->first();

        if (!$shortLink) {
            $shortLink = static::createShortLink($teamId, $personId, $eventId, $type);
        }

        return $shortLink;
    }

    public static function createShortLink($teamId, $personId, $eventId, $type)
    {
        $shortLink = new static();
        $shortLink->team_id = $teamId;
        $shortLink->person_id = $personId;
        $shortLink->event_id = $eventId;
        $shortLink->code = getRandStringForModel(new static(), 'code', 16);
        $shortLink->type = $type;

        $shortLink->save();

        return $shortLink;
    }

    public function createInscription()
    {
        $inscription = null;
        $mainInscription = null;

        if ($this->person_id) {
            $inscription = InscriptionModel::getOrCreatePendingForMainPerson($this->person->getRegisteringPerson()->id, $this->team_id, $this->type, $this->role_id, false);
            $mainInscription = InscriptionModel::getOrCreatePendingForMainPerson($this->person->getRegisteringPerson()->id, $this->team_id, $this->type, $this->role_id, true);
        }

        if (!$inscription) {
            $inscription = new (InscriptionModel::getClass());
            $inscription->type = $this->type;
            $inscription->team_id = $this->team_id;
            $inscription->person_id = $this->person_id;
            $inscription->inscribed_by = $this->type?->basedInInscriptionForOtherPerson() ? $this->person?->getRegisteringPerson()?->id : null;
            $inscription->role_id = $this->role_id;
            $inscription->from_short_link_id = $this->id;
            $inscription->setQrCodeIfEmpty();
        }

        // Both lookups can resolve to the same main row; never let it point to itself.
        if ($mainInscription && $mainInscription->id !== $inscription->id) {
            $inscription->related_inscription_id = $mainInscription->id;
        }

        // A short link PRE-FILLS. Overwriting meant a link built for one event could
        // replace the target a returning registrant already picked, leaving team_id
        // and event_id pointing at two different teams.
        if ($this->event_id && !$inscription->event_id) {
            $inscription->event_id = $this->event_id;
        }

        $inscription->save();

        return $inscription;
    }

    public function getInscriptionUrl()
    {
        return route('inscription-generation-page', [
            'link_code' => $this->code,
        ]);
    }

    public function getQr($size = 200)
    {
        $path = 'qr-codes/short-link-'.$this->id.'.png';
        $disk = config('kompo.default_storage_disk.image');

        if (!Storage::disk($disk)->exists($path)) {
            // 'qrcode' is bound by simplesoftwareio/simple-qrcode and its f9webltd fork alike; the host app installs one.
            $qrCode = app('qrcode')->format('png')->size($size)->generate($this->getInscriptionUrl());

            Storage::disk($disk)->put($path, $qrCode, 'public');
        }

        return Storage::disk($disk)->url($path);
    }

    // SCOPES
    public function scopeForCode($query, $code)
    {
        $query->where('code', $code);
    }
}
