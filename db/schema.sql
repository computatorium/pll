-- Drop any old database if it exists, to avoid conflict with any schema updates.
-- This drops pll and its data before creating the new schema.
DROP DATABASE IF EXISTS pll;
-- Create the database and set collation so that international book titles and authors work.
CREATE DATABASE pll COLLATE utf8mb4_unicode_ci;
-- Use the database for all the table creation to avoid repeating database name.
USE pll;

-- Subjects holds the subjects that works are filed under and that prisoners ask for in letters.
CREATE TABLE subjects (
    subject_id INT PRIMARY KEY AUTO_INCREMENT,
    name       VARCHAR(60) NOT NULL UNIQUE
);

-- Works holds the canonical information about a specific work, which may have multiple editions.
CREATE TABLE works (
    work_id         INT PRIMARY KEY AUTO_INCREMENT,
    ol_key          VARCHAR(20) NOT NULL UNIQUE,
    title           TEXT NOT NULL,
    first_published SMALLINT,
    has_maps        BOOL NOT NULL DEFAULT FALSE
);

-- Authors holds the canonical information about a specific author, who may have multiple works.
CREATE TABLE authors (
    author_id INT PRIMARY KEY AUTO_INCREMENT,
    ol_key    VARCHAR(20) NOT NULL UNIQUE,
    name      TEXT NOT NULL
);

-- work_authors connects a work to its authors, many-to-many.
CREATE TABLE work_authors (
    work_id   INT,
    author_id INT,
    PRIMARY KEY (work_id, author_id),
    FOREIGN KEY (work_id) REFERENCES works (work_id) ON DELETE CASCADE,
    FOREIGN KEY (author_id) REFERENCES authors (author_id) ON DELETE CASCADE
);

-- work_subjects connects a work to its subjects, many-to-many.
CREATE TABLE work_subjects (
    -- The work_id is a foreign key referencing the works table, indicating the work being categorized.
    work_id    INT,
    -- The subject_id is a foreign key referencing the subjects table, indicating the subject the work belongs to.
    subject_id INT,
    PRIMARY KEY (work_id, subject_id),
    FOREIGN KEY (work_id) REFERENCES works (work_id) ON DELETE CASCADE,
    FOREIGN KEY (subject_id) REFERENCES subjects (subject_id) ON DELETE CASCADE
);

-- Editions holds information about a single edition of a work, with an ISBN, an Open Library key, or both.
CREATE TABLE editions (
    -- The edition_id is an autoincrementing unique key for the edition, so an edition can be stored even when it has no ISBN.
    edition_id INT PRIMARY KEY AUTO_INCREMENT,
    -- The work_id is a foreign key referencing the works table, indicating the work this edition belongs to.
    work_id    INT NOT NULL,
    -- The ISBN is a 13-character string that uniquely identifies the edition.
    -- ISBN10s are converted by prepending Bookland's 978 prefix and recalculating the check digit.
    isbn       CHAR(13) UNIQUE,
    -- The ol_key is a unique key for an edition in the Open Library database.
    ol_key     VARCHAR(20) UNIQUE,
    -- The format is an enumerated type (ENUM) indicating the physical format (if known) of the edition.
    -- See https://dev.mysql.com/doc/refman/8.0/en/enum.html for some more info on ENUMs in MySQL.
    format     ENUM('paperback', 'mass_market', 'hardcover', 'spiral', 'other') NOT NULL,
    -- weight_oz is the weight of the edition in decimal ounces recorded to the nearest tenth of an ounce (0.5-400.0 ounces).
    weight_oz  DECIMAL(4,1),
    FOREIGN KEY (work_id) REFERENCES works (work_id),
    -- Make sure that either the ISBN or the Open Library key is present.
    CHECK (isbn IS NOT NULL OR ol_key IS NOT NULL),
    -- The ISBN has to be a 13-character string of digits.
    CHECK (isbn REGEXP '^[0-9]{13}$'),
    -- The weight of a book is between 0.5 and 400 ounces (25 pounds).
    CHECK (weight_oz BETWEEN 0.5 AND 400)
);

-- Publications holds the raw title and author for a publication, which may not match a work.
-- This is to maintain compatibility with works that aren't in the Open Library database.
CREATE TABLE publications (
    -- The publication_id is an autoincrementing unique key for the publication.
    publication_id INT PRIMARY KEY AUTO_INCREMENT,
    -- The raw_title is the title of the publication, as it appears in the source record.
    raw_title      TEXT NOT NULL,
    -- The raw_author is the author of the publication, as it appears in the source record.
    raw_author     TEXT NOT NULL DEFAULT (''),
    -- Titles and author pairs are unique
    -- WEIGHT_STRING gives each full string its collation weights, and TRIM removes trailing space weights.
    -- SHA2 and UNHEX store each set of weights as a 32-byte key while keeping the raw strings intact.
    title_key      BINARY(32) GENERATED ALWAYS AS (
        UNHEX(SHA2(TRIM(TRAILING WEIGHT_STRING(_utf8mb4' ' COLLATE utf8mb4_unicode_ci) FROM WEIGHT_STRING(raw_title)), 256))
    ) STORED,
    author_key     BINARY(32) GENERATED ALWAYS AS (
        UNHEX(SHA2(TRIM(TRAILING WEIGHT_STRING(_utf8mb4' ' COLLATE utf8mb4_unicode_ci) FROM WEIGHT_STRING(raw_author)), 256))
    ) STORED,
    UNIQUE (title_key, author_key)
);

-- publication_matches connects some publications to matching works, many-to-one.
-- A row here links a matched publication to its catalog work so its bans apply to every edition.
CREATE TABLE publication_matches (
    -- The publication_id is a foreign key referencing the publications table, indicating the publication being matched.
    publication_id INT PRIMARY KEY,
    -- The work_id is a foreign key referencing the works table, indicating the work that matches the publication.
    work_id        INT NOT NULL,
    FOREIGN KEY (publication_id) REFERENCES publications (publication_id) ON DELETE CASCADE,
    FOREIGN KEY (work_id) REFERENCES works (work_id) ON DELETE CASCADE
);

-- Restriction types are the different types of restrictions that get applied to copies, packages, and prisons.
-- They have a code ("no_maps"), a label ("No maps"), and a scope ("copy", "package", or "prison").
CREATE TABLE restriction_types (
    -- The restriction_id is an autoincrementing unique key for the restriction type.
    restriction_id INT PRIMARY KEY AUTO_INCREMENT,
    -- The code is a unique string identifier for the restriction type, used in code and queries.
    code           VARCHAR(30) NOT NULL UNIQUE,
    -- The label is a human-readable name used for displaying the restriction in the UI
    label          VARCHAR(100) NOT NULL,
    -- The scope indicates when the restriction will apply, to one copy, one package, or one prison.
    scope          ENUM('copy', 'package', 'prison') NOT NULL
);

-- prison_systems holds the agencies that run prisons, which set banned titles and number their prisoners.
CREATE TABLE prison_systems (
    system_id INT PRIMARY KEY AUTO_INCREMENT,
    name      VARCHAR(100) NOT NULL UNIQUE
);

-- The zip_codes table holds zip codes and the state they are in.
-- It validates that zip codes are 5 digits, and that states are uppercase 2-letter codes (i.e. MN, WI, CA, etc.).
CREATE TABLE zip_codes (
    zip   CHAR(5) PRIMARY KEY,
    state CHAR(2) COLLATE ascii_bin NOT NULL,
    CHECK (zip REGEXP '^[0-9]{5}$'),
    CHECK (state REGEXP '^[A-Z]{2}$')
);

-- Prisons holds the mailing address of a single prison, which belongs to one prison system.
CREATE TABLE prisons (
    prison_id INT PRIMARY KEY AUTO_INCREMENT,
    system_id INT NOT NULL,
    name      VARCHAR(120) NOT NULL,
    address   VARCHAR(150) NOT NULL,
    city      VARCHAR(60) NOT NULL,
    zip       CHAR(5) NOT NULL,
    UNIQUE (system_id, name),
    FOREIGN KEY (system_id) REFERENCES prison_systems (system_id),
    FOREIGN KEY (zip) REFERENCES zip_codes (zip)
);

-- banned_titles connects a prison system to the publications it bans, many-to-many.
CREATE TABLE banned_titles (
    system_id      INT,
    publication_id INT,
    -- The banned_on and reason are NULL when the source list doesn't give them.
    -- A ban without a banned_on date is always in effect.
    banned_on      DATE,
    reason         TEXT,
    PRIMARY KEY (system_id, publication_id),
    FOREIGN KEY (system_id) REFERENCES prison_systems (system_id) ON DELETE CASCADE,
    FOREIGN KEY (publication_id) REFERENCES publications (publication_id) ON DELETE CASCADE
);

-- prison_restrictions connects a prison to the restrictions it applies, many-to-many.
CREATE TABLE prison_restrictions (
    prison_id      INT,
    restriction_id INT,
    -- The source is where the library learned about the restriction, such as the prison website or a returned package.
    source         VARCHAR(100) NOT NULL,
    added_on       DATE NOT NULL,
    -- The max_value is the limit for a package restriction (books or ounces), and is NULL for copy and prison restrictions.
    max_value      INT,
    PRIMARY KEY (prison_id, restriction_id),
    FOREIGN KEY (prison_id) REFERENCES prisons (prison_id) ON DELETE CASCADE,
    FOREIGN KEY (restriction_id) REFERENCES restriction_types (restriction_id),
    CHECK (max_value > 0)
);

-- Volunteers holds a person who works at the library, who may also have a login account.
CREATE TABLE volunteers (
    volunteer_id INT PRIMARY KEY AUTO_INCREMENT,
    name         VARCHAR(100) NOT NULL,
    email        VARCHAR(255) NOT NULL UNIQUE,
    -- The duty is the volunteer's job at the library. What their account may do in the app is set by its role_id.
    duty         ENUM('intake', 'packer', 'coordinator') NOT NULL
);

-- access_roles holds the named sets of permissions that are given to volunteer accounts.
CREATE TABLE access_roles (
    role_id INT PRIMARY KEY AUTO_INCREMENT,
    name    VARCHAR(60) NOT NULL UNIQUE
);

-- Permissions holds the codes for actions in the app that an access role can be allowed to do.
CREATE TABLE permissions (
    permission_code VARCHAR(60) PRIMARY KEY
);

-- role_permissions connects an access role to its permissions, many-to-many.
CREATE TABLE role_permissions (
    role_id         INT,
    permission_code VARCHAR(60),
    PRIMARY KEY (role_id, permission_code),
    FOREIGN KEY (role_id) REFERENCES access_roles (role_id) ON DELETE CASCADE,
    FOREIGN KEY (permission_code) REFERENCES permissions (permission_code) ON DELETE CASCADE
);

-- volunteer_accounts holds the login for a volunteer, one-to-one.
CREATE TABLE volunteer_accounts (
    volunteer_id  INT PRIMARY KEY,
    username      VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    active        BOOL NOT NULL DEFAULT FALSE,
    role_id       INT NOT NULL,
    FOREIGN KEY (volunteer_id) REFERENCES volunteers (volunteer_id) ON DELETE CASCADE,
    FOREIGN KEY (role_id) REFERENCES access_roles (role_id)
);

-- instance_settings holds the settings for a single application instance
CREATE TABLE instance_settings (
    -- The instance_id is always 1, but this provides a unique key and permits future expansion.
    -- The CHECK below limits this version to one settings row.
    instance_id       INT PRIMARY KEY,
    organization_name VARCHAR(100),
    -- The kiosk_display lets volunteers on a shared computer switch which volunteer is working without logging out.
    kiosk_display     BOOL NOT NULL DEFAULT FALSE,
    CHECK (instance_id = 1)
);

-- Prisoners holds a person who writes to the library, identified by their number in a prison system.
CREATE TABLE prisoners (
    prisoner_id     INT PRIMARY KEY AUTO_INCREMENT,
    system_id       INT NOT NULL,
    prisoner_number VARCHAR(20) NOT NULL,
    first_name      VARCHAR(60) NOT NULL,
    last_name       VARCHAR(60) NOT NULL,
    UNIQUE (system_id, prisoner_number),
    INDEX prisoners_name (last_name, first_name),
    FOREIGN KEY (system_id) REFERENCES prison_systems (system_id)
);

-- Releases holds the day a prisoner was released, at most one per prisoner.
CREATE TABLE releases (
    prisoner_id INT PRIMARY KEY,
    released_on DATE NOT NULL,
    FOREIGN KEY (prisoner_id) REFERENCES prisoners (prisoner_id) ON DELETE CASCADE
);

-- Placements holds the history of the prisons a prisoner has been in, and the latest placed_on identifies the prisoner's last recorded prison.
CREATE TABLE placements (
    prisoner_id INT,
    placed_on   DATE,
    prison_id   INT NOT NULL,
    notes       VARCHAR(255) NOT NULL DEFAULT '',
    PRIMARY KEY (prisoner_id, placed_on),
    FOREIGN KEY (prisoner_id) REFERENCES prisoners (prisoner_id) ON DELETE CASCADE,
    FOREIGN KEY (prison_id) REFERENCES prisons (prison_id)
);

-- Copies holds a single physical book the library received, which is a copy of an edition.
-- A copy's status (shelf, packed, shipped, or discarded) comes from its discards and packages, so it isn't stored here.
-- Shipment and return records tell us whether a packaged copy is still out.
CREATE TABLE copies (
    copy_id     INT PRIMARY KEY AUTO_INCREMENT,
    edition_id  INT NOT NULL,
    `condition` ENUM('new', 'good', 'worn', 'highlighted') NOT NULL,
    notes       VARCHAR(255) NOT NULL DEFAULT '',
    received_on DATE NOT NULL,
    FOREIGN KEY (edition_id) REFERENCES editions (edition_id)
);

-- Discards' rows represent the day and reason a copy was discarded.
CREATE TABLE discards (
    copy_id      INT PRIMARY KEY,
    discarded_on DATE NOT NULL,
    reason       VARCHAR(255) NOT NULL,
    FOREIGN KEY (copy_id) REFERENCES copies (copy_id) ON DELETE CASCADE
);


-- restored_discards keeps the history of a copy's earlier discards, one row each time it was restored.
CREATE TABLE restored_discards (
    copy_id        INT,
    restore_number INT,
    discarded_on   DATE NOT NULL,
    reason         VARCHAR(255) NOT NULL,
    restored_on    DATE NOT NULL,
    restored_by    INT NOT NULL,
    PRIMARY KEY (copy_id, restore_number),
    FOREIGN KEY (copy_id) REFERENCES copies (copy_id) ON DELETE CASCADE,
    FOREIGN KEY (restored_by) REFERENCES volunteers (volunteer_id),
    CHECK (restore_number > 0),
    CHECK (restored_on >= discarded_on)
);

-- Letters holds a letter received from a prisoner, which may get a package of books.
CREATE TABLE letters (
    letter_id   INT PRIMARY KEY AUTO_INCREMENT,
    prisoner_id INT NOT NULL,
    received_on DATE NOT NULL,
    notes       VARCHAR(2000) NOT NULL DEFAULT '',
    INDEX letters_received (received_on),
    INDEX letters_prisoner_received (prisoner_id, received_on),
    FOREIGN KEY (prisoner_id) REFERENCES prisoners (prisoner_id)
);

-- letter_subjects connects a letter to the subjects it mentions, many-to-many.
CREATE TABLE letter_subjects (
    letter_id  INT,
    subject_id INT,
    -- The wanted flag is TRUE for subjects the prisoner asked for, and FALSE for subjects they do not want.
    wanted     BOOL NOT NULL DEFAULT TRUE,
    PRIMARY KEY (letter_id, subject_id),
    FOREIGN KEY (letter_id) REFERENCES letters (letter_id) ON DELETE CASCADE,
    FOREIGN KEY (subject_id) REFERENCES subjects (subject_id)
);

-- Packages holds a package of copies packed for one letter, which may be shipped and returned.
CREATE TABLE packages (
    package_id   INT PRIMARY KEY AUTO_INCREMENT,
    letter_id    INT NOT NULL,
    -- The prison_id is the prison the package is addressed to, which a volunteer must update if the prisoner moves before it ships.
    prison_id    INT NOT NULL,
    volunteer_id INT NOT NULL,
    packed_on    DATE NOT NULL,
    INDEX packages_packed (packed_on),
    FOREIGN KEY (letter_id) REFERENCES letters (letter_id),
    FOREIGN KEY (prison_id) REFERENCES prisons (prison_id),
    FOREIGN KEY (volunteer_id) REFERENCES volunteers (volunteer_id)
);

-- package_items connects a package to the copies in it, many-to-many.
CREATE TABLE package_items (
    package_id INT,
    copy_id    INT,
    PRIMARY KEY (package_id, copy_id),
    FOREIGN KEY (package_id) REFERENCES packages (package_id) ON DELETE CASCADE,
    FOREIGN KEY (copy_id) REFERENCES copies (copy_id)
);

-- Shipments holds the day a package was shipped, at most one per package.
CREATE TABLE shipments (
    package_id INT PRIMARY KEY,
    shipped_on DATE NOT NULL,
    INDEX shipments_shipped (shipped_on),
    FOREIGN KEY (package_id) REFERENCES packages (package_id)
);

-- Returns holds the day a shipped package came back from the prison, at most one per package.
CREATE TABLE returns (
    package_id     INT PRIMARY KEY,
    returned_on    DATE NOT NULL,
    -- The restriction_id is the restriction the prison gave as the reason for the return, if any.
    restriction_id INT,
    -- The notes are a summary explanation of the return.
    notes          VARCHAR(255) NOT NULL DEFAULT '',
    -- package_id is a foreign key referencing shipments that indicates the package being returned.
    FOREIGN KEY (package_id) REFERENCES shipments (package_id) ON DELETE CASCADE,
    -- restriction_id is a foreign key referencing restriction_types that indicates the restriction that caused the return, if any.
    FOREIGN KEY (restriction_id) REFERENCES restriction_types (restriction_id)
);
