<?php

use humhub\components\Migration;
use yii\db\Query;

class m260624_100000_activitypub_profile_fields extends Migration
{
    public function safeUp()
    {
        // 1. Category
        $categoryId = (new Query())->select('id')->from('profile_field_category')
            ->where(['title' => 'Fediverse'])->scalar();
        if (!$categoryId) {
            $this->insert('profile_field_category', [
                'title' => 'Fediverse',
                'description' => '',
                'sort_order' => 400,
                'visibility' => 1,
                'is_system' => 1,
            ]);
            $categoryId = (new Query())->select('id')->from('profile_field_category')
                ->where(['title' => 'Fediverse'])->scalar();
        }

        // 2. Fields + columns
        $fields = [
            'activitypub_handle' => ['title' => 'Fediverse Handle', 'sort_order' => 410],
            'activitypub_displayname' => ['title' => 'Fediverse Display Name', 'sort_order' => 420],
        ];
        foreach ($fields as $name => $cfg) {
            $exists = (new Query())->from('profile_field')->where(['internal_name' => $name])->exists();
            if (!$exists) {
                $this->insert('profile_field', [
                    'profile_field_category_id' => $categoryId,
                    'field_type_class' => 'humhub\\modules\\user\\models\\fieldtype\\Text',
                    'internal_name' => $name,
                    'title' => $cfg['title'],
                    'sort_order' => $cfg['sort_order'],
                    'required' => 0,
                    'show_at_registration' => 0,
                    'editable' => 0,   // protected: system-managed, not user-editable
                    'visible' => 1,
                    'is_system' => 1,
                ]);
            }
            if (!in_array($name, $this->db->getTableSchema('profile')->columnNames, true)) {
                $this->safeAddColumn('profile', $name, 'varchar(255) DEFAULT NULL');
            }
        }
    }

    public function safeDown()
    {
        echo "m260624_100000_activitypub_profile_fields cannot be reverted.\n";

        return false;
    }
}
