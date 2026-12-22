export type SampleAuthor = { name: string; slug: string };

export type SampleStory = {
	title: string;
	excerpt: string;
	slug: string;
	image: string;
	alt: string;
	category: string;
	author: SampleAuthor;
	hoursAgo: number;
};

const JAMES = { name: 'James Smith', slug: 'james-smith' };
const MARISOL = { name: 'Marisol Quinn', slug: 'marisol-quinn' };
const MARCUS = { name: 'Marcus Reilly', slug: 'marcus-reilly' };
const DANA = { name: 'Dana Okafor', slug: 'dana-okafor' };
const HAL = { name: 'Hal Brennan', slug: 'hal-brennan' };
const CURTIS = { name: 'Curtis Falk', slug: 'curtis-falk' };
const NORA = { name: 'Nora Doyle', slug: 'nora-doyle' };

export const SAMPLE_AUTHORS: SampleAuthor[] = [ JAMES, MARISOL, MARCUS, DANA, HAL, CURTIS, NORA ];

/**
 * Stories shown in Content Loop previews, in the order a loop takes them, newest first.
 * They are seven Riverbend Gazette demo stories, with its sections and bylines: enough to fill the
 * largest layout, 7 posts, without repeating. Photographs are credited in
 * `src/assets/content-loop-previews/CREDITS.md`.
 */
export const SAMPLE_STORIES: SampleStory[] = [
	{
		title: 'How the paper works became the Rivermill District',
		excerpt:
			'Walter Novak ate lunch beside a paper machine for 36 years; today about 800 people work where the Kettle Paper Works once employed 900.',
		slug: 'rivermill-transformation',
		image: 'rivermill',
		alt: 'A long red-brick mill building with rows of tall windows stands beside an empty street.',
		category: 'News',
		author: JAMES,
		hoursAgo: 2,
	},
	{
		title: 'How Riverbend FC built a pipeline from Fell Creek to DS Stadium',
		excerpt: "Seven players across Riverbend FC's two senior squads came through an academy the club opened before it had a stadium of its own.",
		slug: 'fc-academy-pipeline',
		image: 'fc',
		alt: 'Two players close in on a loose ball during a practice match on a grass field.',
		category: 'Sports',
		author: MARISOL,
		hoursAgo: 9,
	},
	{
		title: 'Bike co-op adds a second repair night and earn-a-bike program',
		excerpt:
			'The volunteer workshop behind the Fell Street hardware store will open Tuesdays as well as Thursdays, and adults can now earn a refurbished bike with 12 hours of shop time.',
		slug: 'bike-coop-expansion',
		image: 'bike',
		alt: 'Spokes radiate from the hub of a bicycle wheel.',
		category: 'News',
		author: MARCUS,
		hoursAgo: 20,
	},
	{
		title: 'City and railroad agree to design a greenway crossing',
		excerpt:
			"A signed memorandum funds engineering for a signalized crossing of the South End rail easement, the first concrete step on the greenway's missing 1.2 miles.",
		slug: 'greenway-crossing-agreement',
		image: 'greenway',
		alt: 'A gravel riverside path runs between a row of trees and the water.',
		category: 'News',
		author: DANA,
		hoursAgo: 27,
	},
	{
		title: 'Otters sign Kettleford left-hander Cody Merrick',
		excerpt:
			"The 23-year-old pitched at Kettleford High before four years of college ball downstate, and joins the bullpen as the staff's only left-handed arm.",
		slug: 'otters-sign-merrick',
		image: 'otters',
		alt: 'A scuffed baseball rests on a dark surface.',
		category: 'Sports',
		author: HAL,
		hoursAgo: 45,
	},
	{
		title: 'Foundry Row learns to make a living between match nights',
		excerpt:
			"The Gantry rings up 10 ordinary Tuesdays' worth of sales on a single Riverbend FC match night, and there are only about 30 of those a year.",
		slug: 'foundry-row-between-match-nights',
		image: 'foundry',
		alt: 'A row of empty wooden stools runs the length of a bar counter.',
		category: 'Business',
		author: CURTIS,
		hoursAgo: 70,
	},
	{
		title: 'Riverbend Memorial builds a residency to keep new nurses',
		excerpt:
			"The hospital's first nurse residency pairs 24 new graduates with mentors for a full year, an answer to losing a quarter of its new nurses within two years.",
		slug: 'memorial-nurse-residency',
		image: 'stethoscope',
		alt: 'A stethoscope rests on a white desk beside a laptop.',
		category: 'Health',
		author: NORA,
		hoursAgo: 98,
	},
];
