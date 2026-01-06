<?php
declare(strict_types=1);

// FluroData abstract class and enum
enum FluroDefinition: string {
    case contact = 'contact';
    case contactdetail = 'contactdetail';
    case roster = 'roster';
    case team = 'team';
    case definition = 'definition';
    case family = 'family';
    case interaction = 'interaction';
    case event = 'event';
    case eventtrack = 'eventtrack';
    case song = 'song';
}

abstract class FluroData {
    // Get JSON representation of a data type in Fluro ('defined/type/$definitionName' endpoint)
    abstract function getTypeDefinition(FluroDefinition $definition): string;

    // Get decoded array of all Fluro data of type $definition ('content/$definition/multiple')
    abstract function getContent(FluroDefinition $definition): array;

    // Helper method that invokes 'jq'
    function jqQuery(string $jqExpr, string $json, array $args = []): string {
        $cmd = ['jq'];

        // Add arguments for jq variables
        foreach ($args as $name => $value) {
			if (!$value) continue;
            $cmd[] = '--argjson';
            $cmd[] = $name;
            $cmd[] = json_encode($value);
        }

        $cmd[] = $jqExpr;

        // Build debug command line equivalent
        $debugCmd = ['echo'];
//        $debugCmd[] = escapeshellarg($json);
        $debugCmd[] = '|';
        $debugCmd = array_merge($debugCmd, $cmd);
        echo "DEBUG: jq equivalent command: " . implode(' ', array_map('escapeshellarg', $debugCmd)) . "\n";

        $process = proc_open(
            $cmd,
            [
                0 => ['pipe', 'r'], // stdin
                1 => ['pipe', 'w'], // stdout
                2 => ['pipe', 'w']  // stderr
            ],
            $pipes
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Failed to start jq process');
        }

        // Send JSON to jq stdin
        fwrite($pipes[0], $json);
        fclose($pipes[0]);

        // Read stdout
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        // Check stderr for errors
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        if ($exitCode !== 0) {
            throw new RuntimeException("jq failed with exit code $exitCode: $errors");
        }

        return $output;
    }

	/**
	 * Get a list of events and who attended them, to map to attendance records.
	 */
	abstract function getEventsWithAttendees() : array;

	/** Get eventtrack subset that map to congregations (according to eventtrack-congregations.json.jq) */
	abstract function getEventTrackCongregations() : array;
	/** Get JSON showing aggregated attendees of all events in an eventtrack */
	abstract function getEventTrackAttendees() : array;

}

class StaticFluroData extends FluroData {
    private string $dataDirectory;

    public function __construct(string $dataDirectory) {
        $this->dataDirectory = $dataDirectory;
    }

    public function getTypeDefinition(FluroDefinition $definition): string {
        $filePath = $this->dataDirectory . '/defined/' . $definition->value . '.json';
		$content = $this->getRawJSON($filePath);
		return $content;

    }

    public function getContent(FluroDefinition $definition): array {
		$jsonFilePath = $this->dataDirectory.'/content/'.$definition->value.'.json';
		$content = $this->getRawJSON($jsonFilePath);
		$decoded = $this->decodeJSON($content);
		return $decoded;
    }

	public function getEventsWithAttendees(): array
	{
		$jsonFilePath = $this->dataDirectory.'/event-attendees.json';
		$content = $this->getRawJSON($jsonFilePath);
		$decoded = $this->decodeJSON($content);
		return $decoded;
	}

	/**
	 * @param string $filePath
	 * @return string
	 */
	private function getRawJSON(string $filePath): string
	{
		if (!file_exists($filePath)) {
			throw new RuntimeException("File not found: $filePath");
		}
		$content = file_get_contents($filePath);
		if ($content === false) {
			throw new RuntimeException("Failed to read content file: $filePath");
		}
		return $content;
	}

	/**
	 * @param string $content
	 * @return mixed
	 */
	public function decodeJSON(string $content): mixed
	{
		$decoded = json_decode($content, true);
		if ($decoded === null) {
			throw new RuntimeException("Failed to decode JSON: ".json_last_error_msg());
		}
		if (!$decoded) {
			throw new RuntimeException("JSON filtered content to nothing.");
		}
		return $decoded;
	}
	public function getEventTrackCongregations(): array
	{
		$jsonFilePath = $this->dataDirectory.'/eventtrack-congregations.json';
		$content = $this->getRawJSON($jsonFilePath);
		$decoded = $this->decodeJSON($content);
		return $decoded;
	}

	function getEventTrackAttendees() : array {
		$jsonFilePath = $this->dataDirectory.'/eventtrack-attendees.json';
		$content = $this->getRawJSON($jsonFilePath);
		$decoded = $this->decodeJSON($content);
		return $decoded;
	}




}