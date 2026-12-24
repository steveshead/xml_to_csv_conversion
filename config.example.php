<?php
/**
 * Optional settings file for hosts where environment variables are hard to
 * set (for example shared hosting). Copy it to config.php in the same
 * folder and fill it in. Environment variables, when set, take priority.
 *
 * Keep config.php out of git (it's in .gitignore) and outside the web root
 * if you can: when the project folder itself is the web root, the included
 * .htaccess stops it being downloaded.
 */
return [
    // Password visitors must enter. Leave empty to allow only this machine.
    'password' => '',

    // Set to true to let anyone use the converter without a password.
    'public_access' => false,

    // Minutes to keep converted files before deleting them (1 to 1440).
    // Uploaded XML is always deleted as soon as it's converted.
    'retention_minutes' => 60,
];
