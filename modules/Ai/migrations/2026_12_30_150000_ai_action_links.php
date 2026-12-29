<?php
/* Changes Goraiya prepared in the chat: which conversation and answer they belong to. The table itself is from the first version and was unused until now. */
return ['up' => ["ALTER TABLE ai_actions ADD COLUMN conversation_id INT UNSIGNED NULL AFTER user_id, ADD COLUMN message_id BIGINT UNSIGNED NULL AFTER conversation_id, ADD KEY idx_aia_conv (conversation_id, message_id), ADD CONSTRAINT fk_aia_conv FOREIGN KEY (conversation_id) REFERENCES ai_conversations(id) ON DELETE CASCADE"],
'down' => ['ALTER TABLE ai_actions DROP FOREIGN KEY fk_aia_conv, DROP KEY idx_aia_conv, DROP COLUMN message_id, DROP COLUMN conversation_id']];
