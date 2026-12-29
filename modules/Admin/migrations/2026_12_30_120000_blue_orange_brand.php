<?php
// The brand is blue and orange now. Stored values that equal the former defaults (the installer saves the brand colour)
// are dropped, so the stylesheet palette, e-mails and PDFs follow; real custom colours are kept.
return ['up' => [
"DELETE FROM settings WHERE (`key`, LOWER(`value`)) IN (('branding.primary_color','#5b4cf5'),('branding.primary_color','#7c5cff'),('appearance.primary_color','#5b4cf5'),('appearance.accent_1','#5b4cf5'),('appearance.accent_3','#f5a524'),('appearance.accent_4','#ff6f59'))",
], 'down' => []];
