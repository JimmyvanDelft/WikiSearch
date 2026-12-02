CREATE TABLE /*_*/search_saved_query (
    ssq_id INTEGER NOT NULL AUTO_INCREMENT,
    ssq_user INTEGER NOT NULL,
    ssq_hash VARCHAR(64) NOT NULL,
    ssq_page INTEGER NOT NULL,
    ssq_query TEXT NOT NULL,
    ssq_updated CHAR(14) NOT NULL,
    ssq_saved SMALLINT NOT NULL DEFAULT 0,
    ssq_checkpoint INTEGER DEFAULT NULL,
    PRIMARY KEY (ssq_id)
) /*$wgDBTableOptions*/;
CREATE UNIQUE INDEX /*i*/ssq_user_hash ON /*_*/search_saved_query (ssq_user, ssq_hash);
CREATE INDEX /*i*/ssq_checkpoint ON /*_*/search_saved_query (ssq_checkpoint, ssq_id);
