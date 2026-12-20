<?php

/**
 * Ensures every plugin class lives under MassINC\Hiring (not the shared
 * MassINC root namespace) so other MassINC WordPress plugins can be active
 * alongside this one without class collisions.
 */
class Test_Namespace_Isolation extends WP_UnitTestCase {

    public function test_plugin_classes_use_hiring_namespace() {
        $classes = [
            'API',
            'Attachments',
            'BotProtection',
            'Database',
            'Notifications',
            'StaffNames',
            'Models\\Application',
            'Models\\Attachment',
            'Models\\Candidate',
            'Models\\Job',
            'Models\\Model',
            'Models\\Note',
            'Models\\Rating',
        ];

        foreach ($classes as $relative) {
            $this->assertTrue(
                class_exists('MassINC\\Hiring\\' . $relative),
                "Expected class MassINC\\Hiring\\{$relative} to exist."
            );
            $this->assertFalse(
                class_exists('MassINC\\' . $relative),
                "Class MassINC\\{$relative} must not be declared in the root MassINC namespace."
            );
        }
    }
}
