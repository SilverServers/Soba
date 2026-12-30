-- Migration 190: a file made for a rental or a booking is known as one
-- (`Media\Access`).
--
-- A signed copy, the signature drawn on it, a rental's agreement, the
-- signature for the site and the photos taken at check-out and check-in are
-- private files of the media library, and the library showed them to every
-- role. They go with the rental or the booking now, seen by whoever opens
-- those: `belongs_to` is 'rental' on each.

UPDATE attachments a
   SET a.belongs_to = 'rental'
 WHERE a.belongs_to IS NULL
   AND a.visibility = 'private'
   AND (EXISTS (SELECT 1 FROM document_signatures d WHERE d.signature_id = a.id OR d.pdf_id = a.id)
        OR EXISTS (SELECT 1 FROM rental_agreements r WHERE r.pdf_id = a.id OR r.office_pdf_id = a.id)
        OR EXISTS (SELECT 1 FROM rentals t WHERE t.staff_signature_id = a.id)
        OR EXISTS (SELECT 1 FROM rental_photos p WHERE p.attachment_id = a.id));
