<?php
// Titles pasted from chats kept their bold marks (*Minutes of Meeting*): the marks around them go, in meetings and in the logs made from them.
return [
  'up' => ["UPDATE `meeting_transcripts` SET `title`=TRIM(TRIM(BOTH '*' FROM TRIM(`title`))) WHERE `title` LIKE '*%*' AND CHAR_LENGTH(TRIM(BOTH '*' FROM `title`))>1",
    "UPDATE `client_activities` SET `title`=TRIM(TRIM(BOTH '*' FROM TRIM(`title`))) WHERE `type`='meeting' AND `title` LIKE '*%*' AND CHAR_LENGTH(TRIM(BOTH '*' FROM `title`))>1"],
  'down' => []];
