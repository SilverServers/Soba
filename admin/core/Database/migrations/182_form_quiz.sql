-- Migration 182: a quiz's score and result, kept with each submission.
--
-- A form can be a quiz (`Forms\Quiz`): by points, each choice carries points
-- and the score falls in a result's range; by outcome, each choice counts
-- toward a result and the one counted most is the taker's. `quiz_score` is the
-- score a quiz by points gave, NULL for any other submission; `quiz_result` is
-- the title of the result the taker was shown, as it read then, NULL when
-- none was. Kept as taken, so renaming or removing a result later leaves what
-- each taker was told as it was.
--
-- The key lists one form's submissions by their result, as the inbox's filter
-- asks.
--
-- IF NOT EXISTS, as 107's.
ALTER TABLE form_submissions
    ADD COLUMN IF NOT EXISTS quiz_score  INT          NULL DEFAULT NULL AFTER is_test,
    ADD COLUMN IF NOT EXISTS quiz_result VARCHAR(200) NULL DEFAULT NULL AFTER quiz_score,
    ADD KEY IF NOT EXISTS idx_form_submissions_quiz (form_id, status, quiz_result, submitted_at);
