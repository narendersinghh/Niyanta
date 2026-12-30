<?php
/* An answer of Goraiya is finished on the server even when its page is gone: since when it is being written, and what went wrong with the last one. */
return ['up' => ['ALTER TABLE ai_conversations ADD COLUMN answering_since DATETIME NULL, ADD COLUMN failed VARCHAR(500) NULL'],
'down' => ['ALTER TABLE ai_conversations DROP COLUMN failed, DROP COLUMN answering_since']];
