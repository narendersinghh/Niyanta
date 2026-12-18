<?php
// The sidebar is black now: a stored sidebar colour equal to the old navy default would keep it blueish, so it is dropped (custom colours are kept).
return ['up' => ["DELETE FROM settings WHERE `key`='appearance.sidebar_color' AND LOWER(`value`) IN ('#13122b','#111116')"], 'down' => []];
