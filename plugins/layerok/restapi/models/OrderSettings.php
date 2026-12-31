<?php

namespace Layerok\RestApi\Models;

use Model;
use Validator;

class OrderSettings extends Model
{
    public $implement = [\System\Behaviors\SettingsModel::class];

    public $settingsCode = 'layerok_restapi_order_settings';

    public $settingsFields = '$/layerok/restapi/models/settings/order_fields.yaml';

    public $rules = [
        'takeaway_min_sum' => 'nullable|integer|min:0',
    ];

    public function beforeSave()
    {
        $validator = Validator::make($this->value, $this->rules);
        $validator->validate();
    }
}
