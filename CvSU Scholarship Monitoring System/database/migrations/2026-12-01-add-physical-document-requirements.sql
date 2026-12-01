-- Run once on existing installations after selecting scholarship_system_v4.
ALTER TABLE scholarship_program
    ADD COLUMN physical_docs_text TEXT AFTER required_docs_text;

UPDATE scholarship_program
SET required_docs_text = REPLACE(
        required_docs_text,
        CONCAT(CHAR(10), 'Ordinary long white folder with plastic fastener'),
        ''
    ),
    physical_docs_text = 'Ordinary long white folder with plastic fastener'
WHERE code = 'TES';
