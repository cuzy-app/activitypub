<?php

use humhub\components\Migration;
use yii\db\Query;

/**
 * Removes the schema of the module: its tables, and its profile fields with their columns in the `profile` table
 */
class uninstall extends Migration
{
    public function safeUp()
    {
        // Tables pointing to others first
        foreach ([
            'activitypub_delivery_log',
            'activitypub_follow',
            'activitypub_activity_log',
            'activitypub_space_community',
            'activitypub_object',
            'activitypub_remote_actor',
            'activitypub_local_actor',
        ] as $table) {
            $this->safeDropTable($table);
        }

        // The profile fields created by m260624_100000_activitypub_profile_fields, and their columns
        foreach (['activitypub_handle', 'activitypub_displayname'] as $name) {
            $this->delete('profile_field', ['internal_name' => $name]);
            $this->safeDropColumn('profile', $name);
        }

        // Their category, unless an administrator added other fields to it
        $categoryId = (new Query())->select('id')->from('profile_field_category')->where(['title' => 'Fediverse'])->scalar();
        if ($categoryId && !(new Query())->from('profile_field')->where(['profile_field_category_id' => $categoryId])->exists()) {
            $this->delete('profile_field_category', ['id' => $categoryId]);
        }
    }

    public function safeDown()
    {
        echo "uninstall cannot be reverted.\n";

        return false;
    }
}
