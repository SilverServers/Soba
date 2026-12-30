-- Migration 188: a file sent with a form is known as one (`Forms\Access`).
--
-- What a form's file and signature fields bring in is kept as private files of
-- the media library, and the library showed them to every role. Which roles
-- read submissions is now chosen on Security → People and access, and a file
-- goes with the submission it was sent with: `belongs_to` is 'form' on one a
-- form brought in, and NULL on the library's own.

ALTER TABLE attachments
    ADD COLUMN IF NOT EXISTS belongs_to VARCHAR(20) NULL DEFAULT NULL AFTER visibility;

-- THE ONES ALREADY HERE: private, with nobody named as their uploader, and
-- either still under the words a form gives them or under the random name it
-- keeps them by. A signed document's files have such a name too, and are the
-- document's.
UPDATE attachments a
   SET a.belongs_to = 'form'
 WHERE a.visibility = 'private'
   AND a.uploaded_by IS NULL
   AND (a.alt_text IN ('Uploaded through a form', 'Signature drawn on a form')
        OR (a.filename REGEXP '^[0-9a-f]{32}[.]'
            AND NOT EXISTS (SELECT 1 FROM document_signatures d WHERE d.signature_id = a.id OR d.pdf_id = a.id)
            AND NOT EXISTS (SELECT 1 FROM rental_agreements r WHERE r.pdf_id = a.id OR r.office_pdf_id = a.id)
            AND NOT EXISTS (SELECT 1 FROM rentals t WHERE t.staff_signature_id = a.id)));
