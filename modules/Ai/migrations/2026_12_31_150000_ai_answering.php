<?php
/* An answer of Goraiya is finished on the server even when its page is gone: since when it is being written, what went wrong with the last one, and the key the page gave the question (the next page looks for it). */
return ['up' => ['ALTER TABLE ai_conversations ADD COLUMN answering_since DATETIME NULL, ADD COLUMN failed VARCHAR(500) NULL, ADD COLUMN asked CHAR(16) NULL'],
'down' => ['ALTER TABLE ai_conversations DROP COLUMN asked, DROP COLUMN failed, DROP COLUMN answering_since']];
