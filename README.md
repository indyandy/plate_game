# License Plate Game

## Overview

Classic road trip game where travelers try to find as many license plates from 
different states or countries as possible.

## Scoring

Multiple scores are tracked:

* Total State Count points
* Adjacent State points
* State Capital Distance points
* Bonus points for unique or rare plates

### Total State Count Points

Simple count of states with a license plate found.

### Adjacent State Points

Using the travelers home state, points are awarded for a license plate based on
how many states away it is from their home state. 

For example:

Indiana (home state) -> Illinois = 1 point
Indiana (home state) -> Tennessee = 2 points

### State Capital Distance Points

Points are given for the mileage distance between the travelers home state's 
capital and the capital of the state where a license plate was found. 
Mileages are calculated using longitudes and latitudes.

For example:

Indiana (home state) -> Indianapolis to Columbus, OH = 100 miles
Indiana (home state) -> Indianapolis to Nashville, TN = 300 miles

### Bonus Points

Bonus points are awarded for unique or rare plates. Different point amounts 
are awarded based on the rarity of the plate.

For example:

Federal Government Plate = 50 points
Canadian Plate = 25 points

## Development

### Application Architecture

Application uses PHP and MySQL for backend processing, storage and frontend display.

### Interface Design

Mobile first design with a simple interface that displays the current score and
allows players to select states and record bonus plate categories.

## Deployment

### Requirements

* Apache/Nginx web server
* PHP >= 8.2
* MySQL/MariaDB database
* Composer

Install PHP dependencies with `composer install`. Copy `config_example.php` to
`config.php` and update the application base URL (the player page URL) and
database connection settings. The local `config.php` and Composer's generated
`vendor/` directory are ignored by Git.

Install the database tables and seed data from the project root with
`php install.php`. The installer runs from the command line and skips tables
that already exist. To add a future table, add a matching SQL file under `sql/`
named after the table (for example, `new_table.sql`) and add it to the ordered
file list in `install.php` after its dependencies.

Run `php migrate.php` after installing or deploying updates. It applies the
tracked schema changes for player PIN recovery, including to existing databases.

Run the end-to-end checks against the configured database with
`php tests/integration.php`. The test wraps its temporary game and player data
in a transaction and rolls it back when complete.
