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

const CURTIS = { name: 'Curtis Falk', slug: 'curtis-falk' };
const ROSA = { name: 'Rosa Delgado', slug: 'rosa-delgado' };
const MARISOL = { name: 'Marisol Quinn', slug: 'marisol-quinn' };
const PRIYA = { name: 'Priya Verma', slug: 'priya-verma' };
const ELLIS = { name: 'Ellis Thorne', slug: 'ellis-thorne' };
const MARCUS = { name: 'Marcus Reilly', slug: 'marcus-reilly' };
const JAMES = { name: 'James Smith', slug: 'james-smith' };
const SIMONE = { name: 'Simone Adeyemi', slug: 'simone-adeyemi' };

export const SAMPLE_AUTHORS: SampleAuthor[] = [ CURTIS, ROSA, MARISOL, PRIYA, ELLIS, MARCUS, JAMES, SIMONE ];

/**
 * Stories shown in Content Loop previews, in the order a loop takes them.
 * They are the Riverbend Gazette demo newspaper's latest stories with a featured image, newest first, with its
 * sections and bylines. Photographs are credited in `src/assets/content-loop-previews/CREDITS.md`.
 */
export const SAMPLE_STORIES: SampleStory[] = [
	{
		title: 'Ridgeline starts hiring a year early for its fifth line',
		excerpt:
			'The machine shop will train its first 15 operators on its four existing lines through next year, so the new line has a crew the day its machines arrive.',
		slug: 'ridgeline-hires-early-for-fifth-line',
		image: 'ridgeline',
		alt: 'A face mill cuts across a long steel part, scattering blue and silver metal chips across the machine bed.',
		category: 'Business',
		author: CURTIS,
		hoursAgo: 2,
	},
	{
		title: "Lantern Night's numbered lanterns go on sale Tuesday",
		excerpt:
			'Lena Ruiz has hand-printed 400 shades showing the four mill stacks at dusk, and the $45 lanterns pay for the candles, floats and recovery crew.',
		slug: 'lantern-night-numbered-lanterns-on-sale',
		image: 'lantern',
		alt: 'Three ink rollers and two palette knives rest on a glass inking slab beside a printing press.',
		category: 'Arts & Culture',
		author: ROSA,
		hoursAgo: 20,
	},
	{
		title: 'How Riverbend FC built a pipeline from Fell Creek to DS Stadium',
		excerpt: "Seven players across Riverbend FC's two senior squads came through an academy the club opened before it had a stadium of its own.",
		slug: 'fc-academy-pipeline',
		image: 'fc',
		alt: 'Two players close in on a loose ball during a practice match on a grass field.',
		category: 'Sports',
		author: MARISOL,
		hoursAgo: 23,
	},
	{
		title: 'Library Friends will fund child care at Northgate diploma classes',
		excerpt:
			'From January, parents in the free evening equivalency classes at the Northgate branch can leave their children with paid sitters across the hall.',
		slug: 'northgate-diploma-classes-childcare',
		image: 'library',
		alt: "Small round tables and child-size chairs stand among low bookshelves in an empty children's library.",
		category: 'Education',
		author: PRIYA,
		hoursAgo: 25,
	},
	{
		title: 'Kettle River flood: what is open, closed and still under water',
		excerpt:
			'The Kettle crested at 21.3 feet Friday evening and is falling, and this is what stays closed, what is open and where to find shelter.',
		slug: 'kettle-river-flood-what-to-know-as-the-water-rises',
		image: 'flood',
		alt: 'Brown floodwater covers a riverside path and its railings among bare trees under a gray sky.',
		category: 'News',
		author: ELLIS,
		hoursAgo: 52,
	},
	{
		title: 'Sandbags go out by the truckload at the Depot Street yard',
		excerpt:
			'Public works handed out filled sandbags all morning, 25 to a household, as Water Street shops and Northgate renters braced for a crest near 19 feet.',
		slug: 'sandbags-go-out-at-the-depot-street-yard',
		image: 'sandbags',
		alt: 'Burlap sandbags are piled against the foot of a metal door beside a brick wall.',
		category: 'News',
		author: MARCUS,
		hoursAgo: 71,
	},
	{
		title: 'How the paper works became the Rivermill District',
		excerpt:
			'Walter Novak ate lunch beside a paper machine for 36 years; today about 800 people work where the Kettle Paper Works once employed 900.',
		slug: 'rivermill-transformation',
		image: 'rivermill',
		alt: 'A long red-brick mill building with rows of tall windows stands beside an empty street.',
		category: 'News',
		author: JAMES,
		hoursAgo: 99,
	},
	{
		title: 'Beth Cardoso welds the valve works back into the city',
		excerpt:
			'The Stock House sculptor builds her herons and river forms from castings and scrap salvaged when the old valve works was cleared, one dwindling stockpile at a time.',
		slug: 'cardoso-scrap-steel',
		image: 'cardoso',
		alt: 'A heron and two ducklings, built from welded scrap steel, stand among metal reeds on a dark stone plinth.',
		category: 'Arts & Culture',
		author: ROSA,
		hoursAgo: 257,
	},
	{
		title: 'Sensors on the 1936 bridge now tell the city how the steel feels',
		excerpt:
			'Strain gauges fitted during the expansion joint replacement stream data to a Riverbend State lab, replacing guesswork about the truss with measurements.',
		slug: 'bridge-strain-sensors',
		image: 'bridge',
		alt: 'Riveted steel beams cross beneath the deck of an old truss bridge.',
		category: 'Science & Technology',
		author: SIMONE,
		hoursAgo: 451,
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
		hoursAgo: 550,
	},
	{
		title: 'Sensor study maps which Riverbend streets run hottest',
		excerpt:
			"Forty sensors hung on light poles through a full summer found Northgate's brick blocks holding up to 7 degrees more evening heat than Ashgrove's shaded streets.",
		slug: 'heat-island-study',
		image: 'heat',
		alt: 'White paint marks a parking space on an empty asphalt lot.',
		category: 'Environment',
		author: ELLIS,
		hoursAgo: 639,
	},
	{
		title: 'Riverbend State enrollment rises for a second straight year',
		excerpt:
			'The university counts about 14,500 students this fall, up about 2%, with nursing and engineering growing fastest and off-campus housing tightening.',
		slug: 'rsu-enrollment-rises',
		image: 'rsu',
		alt: 'A modern university building curves behind a wide campus lawn.',
		category: 'Education',
		author: PRIYA,
		hoursAgo: 764,
	},
];
