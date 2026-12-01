-- Run once after adding physical_docs_text to existing installations.
UPDATE scholarship_program
SET physical_docs_text = CASE
        WHEN code = 'TES' THEN CONCAT(
            required_docs_text,
            CHAR(10),
            'Ordinary long white folder with plastic fastener'
        )
        ELSE required_docs_text
    END,
    important_rules_text = CASE
        WHEN LOCATE(
            'Uploaded digital copies are for backup only.',
            COALESCE(important_rules_text, '')
        ) > 0 THEN important_rules_text
        ELSE CONCAT_WS(
            CHAR(10),
            NULLIF(important_rules_text, ''),
            'Uploaded digital copies are for backup only. Submit all required documents in person.'
        )
    END;
