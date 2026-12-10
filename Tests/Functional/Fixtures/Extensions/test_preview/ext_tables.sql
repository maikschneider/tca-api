CREATE TABLE tx_testpreview_item (
	item_type varchar(32) DEFAULT '0' NOT NULL,
	main_tag int(11) unsigned DEFAULT '0' NOT NULL
);

CREATE TABLE tx_testpreview_child (
	parent_id int(11) unsigned DEFAULT '0' NOT NULL,
	role varchar(32) DEFAULT '' NOT NULL,
	priority int(11) DEFAULT NULL
);
