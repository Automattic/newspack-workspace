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
	tagLabels?: string[];
	sponsor?: string;
};

const MARCUS = { name: 'Marcus Reilly', slug: 'marcus-reilly' };
const SIMONE = { name: 'Simone Adeyemi', slug: 'simone-adeyemi' };
const ERIN = { name: 'Erin Delaney', slug: 'erin-delaney' };
const ROSA = { name: 'Rosa Delgado', slug: 'rosa-delgado' };
const NORA = { name: 'Nora Doyle', slug: 'nora-doyle' };
const HAL = { name: 'Hal Brennan', slug: 'hal-brennan' };
const PRIYA = { name: 'Priya Verma', slug: 'priya-verma' };
const NATE = { name: 'Nate Gallagher', slug: 'nate-gallagher' };
const ANNE = { name: 'Anne Larkin', slug: 'anne-larkin' };
const PAUL = { name: 'Paul Lindgren', slug: 'paul-lindgren' };

export const SAMPLE_AUTHORS: SampleAuthor[] = [ MARCUS, SIMONE, ERIN, ROSA, NORA, HAL, PRIYA, NATE, ANNE, PAUL ];

/**
 * Stories shown in Content Loop previews, in the order a loop takes them.
 * Images are public domain (CC0 or PDM) photographs.
 */
export const SAMPLE_STORIES: SampleStory[] = [
	{
		title: 'Fell Street culvert bids come in $1.5 million over the estimate',
		excerpt:
			'Three contractors bid to replace the 1961 culverts under Fell Street, and the lowest came in well above what the city set aside for construction.',
		slug: 'fell-street-culvert-bids',
		image: 'culvert',
		alt: 'A shallow creek runs through a two-cell concrete culvert beneath a road with a metal guardrail.',
		category: 'News',
		author: MARCUS,
		hoursAgo: 2,
		tagLabels: [ 'Analysis' ],
	},
	{
		title: 'Volunteers count the stars the county can still see',
		excerpt:
			'Two dozen residents take monthly darkness readings from their own backyards, building the sky-brightness record the observatory uses to track light pollution.',
		slug: 'sky-counts',
		image: 'stars',
		alt: 'The Milky Way spreads across a clear, star-filled night sky.',
		category: 'Science',
		author: SIMONE,
		hoursAgo: 5,
	},
	{
		title: "The Orvanne's Tuesday films are the city's best cheap night",
		excerpt:
			'For less than the price of a weekend show, the 1927 movie palace puts a film on its big screen every Tuesday, and the room fills with regulars.',
		slug: 'orvanne-tuesdays',
		image: 'cinema',
		alt: 'Rows of red velvet cinema seats with wooden armrests stand empty.',
		category: 'Arts',
		author: NATE,
		hoursAgo: 9,
	},
	{
		title: 'How a valve shop became the room bands route around',
		excerpt:
			"The Valvery's booker works the gap between bigger cities, selling touring acts a 600-capacity machine shop with a crane still bolted to the ceiling.",
		slug: 'valvery-booking',
		image: 'stage',
		alt: 'A single microphone stands lit on a dark, empty stage.',
		category: 'Music',
		author: ROSA,
		hoursAgo: 14,
	},
	{
		title: 'Get the car ready for a winter of snow on the interstate',
		excerpt:
			'The busiest week of the year at Pellmont Tire and Brake is the one after a big snow. Here is what to check now: tread, tire pressure, the battery, the wipers and the brakes.',
		slug: 'winter-car-checklist',
		image: 'snow',
		alt: 'A city street with parked cars dusted in snow runs between frosted trees.',
		category: 'Sponsored',
		author: ERIN,
		hoursAgo: 20,
		sponsor: 'Pellmont Tire and Brake',
	},
	{
		title: "Interpreters carry the county court's other languages",
		excerpt:
			'Two staff interpreters and a short list of contract hires handle about 3,900 hearings a year in county court, and about 90 were postponed for lack of one.',
		slug: 'court-interpreters',
		image: 'courtroom',
		alt: 'An empty wood-paneled courtroom with long wooden tables, chairs and benches under rows of tall windows.',
		category: 'Courts',
		author: PAUL,
		hoursAgo: 26,
		tagLabels: [ 'Long read' ],
	},
	{
		title: 'Bus ridership climbs for a third straight year',
		excerpt:
			'The transit agency logged about 2.6 million trips over the past year, up 9%, with the route between the depot and the north side carrying the most riders.',
		slug: 'bus-ridership-climbs',
		image: 'bus',
		alt: 'Seated passengers fill a bus cabin seen from the back row.',
		category: 'News',
		author: MARCUS,
		hoursAgo: 31,
	},
	{
		title: 'Ridgecats sign hometown lefty Jory Pellwick',
		excerpt:
			'The 23-year-old pitched at the local high school before four years of college ball downstate, and joins the bullpen as the staff’s only left-handed arm.',
		slug: 'ridgecats-sign-pellwick',
		image: 'baseball',
		alt: 'A scuffed baseball rests on a dark surface.',
		category: 'Sports',
		author: HAL,
		hoursAgo: 40,
	},
	{
		title: 'Schools launch text alerts for late buses',
		excerpt:
			'Families will get a text when a route runs more than 10 minutes behind, replacing the phone tree that reached parents after the bus did.',
		slug: 'bus-delay-alerts',
		image: 'school-buses',
		alt: 'Yellow school buses wait in a row at the curb outside a school, with bare trees behind them.',
		category: 'Education',
		author: PRIYA,
		hoursAgo: 49,
	},
	{
		title: 'Sensors on the 1936 bridge now tell the city how the steel feels',
		excerpt:
			'Strain gauges fitted during the expansion joint replacement stream data to a university lab, replacing guesswork about the truss with measurements.',
		slug: 'bridge-sensors',
		image: 'bridge',
		alt: 'Riveted steel beams cross beneath the deck of an old truss bridge.',
		category: 'Science',
		author: SIMONE,
		hoursAgo: 58,
	},
	{
		title: 'The hospital builds a residency to keep new nurses',
		excerpt:
			'Its first nurse residency pairs 24 new graduates with mentors for a full year, an answer to losing a quarter of its new nurses within two years.',
		slug: 'nurse-residency',
		image: 'stethoscope',
		alt: 'A stethoscope rests on a white desk beside a laptop.',
		category: 'Health',
		author: NORA,
		hoursAgo: 70,
	},
	{
		title: 'Painted turtles settle on the bottom of the park lagoon',
		excerpt:
			"The turtles that crowded the lagoon's logs all summer will sit in the mud until spring, slowing their bodies so far that they barely need air.",
		slug: 'painted-turtles',
		image: 'pond',
		alt: 'Brown, withered leaves float on a still pond under a cloudy sky, with bare trees and dry reeds on the far bank.',
		category: 'Environment',
		author: ANNE,
		hoursAgo: 80,
	},
];
