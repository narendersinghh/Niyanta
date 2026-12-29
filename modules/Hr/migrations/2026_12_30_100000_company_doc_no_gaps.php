<?php
// Drafts Goraiya wrote with [to confirm] marks and nobody edited are written again as finished texts, into the same document (DocWriter::run()).
return [
  'up' => ["UPDATE `company_doc_jobs` j JOIN `company_documents` d ON d.`id`=j.`document_id` SET j.`status`='queued', j.`attempts`=0, j.`error`=NULL, j.`started_at`=NULL, j.`finished_at`=NULL WHERE j.`status`='done' AND d.`source`='written' AND d.`status`='draft' AND d.`version`=0 AND d.`draft_rev`=1 AND d.`draft_html` LIKE '%confirm%]%'"],
  'down' => []];
