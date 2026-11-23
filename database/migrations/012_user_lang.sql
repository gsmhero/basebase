-- Interface language chosen by the user (NULL = no choice yet: the site default, Russian, is used). Existing users stay NULL.
ALTER TABLE users ADD COLUMN lang VARCHAR(5) NULL DEFAULT NULL;
